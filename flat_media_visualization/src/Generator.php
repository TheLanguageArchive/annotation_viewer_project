<?php

namespace Drupal\flat_media_visualization;

use Drupal\Core\Queue\DatabaseQueue;
use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\Core\Site\Settings;
use Drupal\file\FileInterface;
use Drupal\file\Entity\File;
use Symfony\Component\Process\Process;

/** Manages a durable queue and private, versioned derivative files. */
class Generator {
  const VERSION = 1;
  const TIMEOUT = 3600;
  // Generation locks and worker job records are renewed by every heartbeat,
  // so those of a killed worker lapse within this many seconds.
  const LEASE = 120;
  // Failed attempts per source version before the long cooldown applies.
  const MAX_ATTEMPTS = 3;
  const FAILURE_COOLDOWN = 86400;

  /** Identifies this process's worker job records. */
  private string $owner;

  /** The queue item this worker process is handling, if any. */
  private ?array $job = NULL;

  /** The generation lock to renew with each heartbeat, if any. */
  private ?string $activeLock = NULL;

  public function __construct(
    private readonly SourceCacheLocator $sourceCacheLocator,
    private readonly ArtifactStorage $artifactStorage,
  ) {
    $this->owner = bin2hex(random_bytes(8));
  }

  /** Failed attempts allowed per source version before the cooldown. */
  public static function maxAttempts(): int {
    return max(1, (int) Settings::get('flat_visualization_max_attempts', self::MAX_ATTEMPTS));
  }

  /** Seconds to wait after the given number of consecutive failures. */
  public static function retryDelay(int $failures): int {
    if ($failures >= self::maxAttempts()) {
      return max(60, (int) Settings::get('flat_visualization_failure_cooldown', self::FAILURE_COOLDOWN));
    }
    // 60 s, 5 min, 25 min, then hourly when more attempts are configured.
    return min(3600, 60 * 5 ** max(0, $failures - 1));
  }

  public function key(FileInterface $file): string {
    $local = \Drupal::service('file_system')->realpath($file->getFileUri());
    $mtime = $local && is_file($local) ? filemtime($local) : NULL;
    return hash('sha256', json_encode([self::VERSION, $file->uuid(), $file->getFileUri(), $file->getSize(), $file->getChangedTime(), $mtime]));
  }

  public function directory(string $key, ?FileInterface $file = NULL): string {
    if ($file && ($prefix = $this->sourceCacheLocator->prefix($file)) !== NULL) {
      // Legacy directory identity for maintenance; source artifacts are flat.
      return $prefix . '.visualizations';
    }
    $root = Settings::get('file_private_path');
    if (!$root) throw new \RuntimeException('Configure file_private_path outside the web root.');
    // Looking for cached results must not require write access.
    return rtrim($root, '/') . '/flat-visualizations/' . $key;
  }

  /** Returns one private or source-adjacent artifact path. */
  public function artifact(string $key, ?FileInterface $file, string $name): ?string {
    if ($file && ($prefix = $this->sourceCacheLocator->prefix($file)) !== NULL) {
      $name = $name === 'manifest.json' ? 'visualization.json' : $name;
      return $prefix . '.' . $name;
    }
    return Settings::get('file_private_path') ? $this->directory($key) . '/' . $name : NULL;
  }

  public function status(string $key, ?FileInterface $file = NULL): array {
    // Do not invalidate existing v1 caches: they already contain both outputs.
    foreach (['manifest.json' => 'ready', 'waveform.json' => 'pending'] as $name => $status) {
      $path = $this->artifact($key, $file, $name);
      $metadata = $this->artifactStorage->metadata($key, $name, $path);
      if ($metadata !== NULL) {
        // Flat source-adjacent names are reused after a source replacement.
        // Do not advertise old data while its replacement is being generated.
        if ($file && $this->sourceCacheLocator->prefix($file) !== NULL && ($metadata['cache_key'] ?? NULL) !== $key) continue;
        return ['status' => $status, 'waveform_status' => 'ready',
          'spectrogram_status' => $status] + $metadata;
      }
    }
    return ['status' => 'pending', 'waveform_status' => 'pending', 'spectrogram_status' => 'pending'];
  }

  public function request(FileInterface $file, bool $background = FALSE): array {
    $key = $this->key($file);
    $status = $this->status($key, $file);
    if ($status['status'] === 'ready') return $status;
    $state = \Drupal::keyValue('flat_media_visualization');
    $lock = \Drupal::lock();
    if (!$lock->acquire('flat-viz-request:' . $key, 10)) return $status;
    try {
      $current = $state->get($key);
      $promote = !$background && ($current['background'] ?? FALSE);
      // Legacy pending entries had a one-day expiry. Requeue those immediately.
      $legacy = $current && !isset($current['queued_at']);
      if (!$current || $current['expires'] < time() || $promote || $legacy) {
        $queue = $background ? 'flat_media_visualization_background' : 'flat_media_visualization';
        if (!\Drupal::queue($queue)->createItem(['fid' => $file->id(), 'key' => $key])) {
          throw new \RuntimeException('Cannot enqueue visualization.');
        }
        // Keep the failure count: the attempt limit spans re-enqueues.
        $current = ['status' => 'pending', 'expires' => time() + self::TIMEOUT + 120,
          'queued_at' => time(), 'background' => $background, 'failures' => (int) ($current['failures'] ?? 0)];
        $state->set($key, $current);
      }
      if ($current['status'] === 'failed') {
        $status['status'] = 'failed';
        if ($status['waveform_status'] !== 'ready') $status['waveform_status'] = 'failed';
        $status['spectrogram_status'] = 'failed';
        $status['message'] = 'Unable to prepare this recording. Please retry shortly.';
      }
      $heartbeat = $state->get('worker', []);
      if ($current['status'] !== 'failed' && time() - $current['queued_at'] > 30 && ($heartbeat['until'] ?? 0) < time()) {
        $status['status'] = 'unavailable';
        $status['message'] = 'Preparation is temporarily unavailable. Please try again later.';
      }
      return $status;
    }
    finally { $lock->release('flat-viz-request:' . $key); }
  }

  /** Shared resource notifications expose state only, never derivative bytes. */
  private function notify(string $key, string $view, string $status): void {
    if (\Drupal::hasService('flat_browser.push') && \Drupal::service('flat_browser.push')->enabled()) {
      \Drupal::service('flat_browser.push')->publishResource('visualization:' . $key,
        'visualization.status', ['key' => $key, 'view' => $view, 'status' => $status]);
    }
  }

  public function heartbeat(bool $busy = FALSE): void {
    \Drupal::keyValue('flat_media_visualization')->set('worker', [
      'updated' => time(), 'until' => time() + 30,
    ]);
    if ($this->job) $this->renewJob();
    if ($this->activeLock !== NULL && !\Drupal::lock()->acquire($this->activeLock, self::LEASE)) {
      \Drupal::logger('flat_media_visualization')->warning('Lost generation lock @lock.', ['@lock' => $this->activeLock]);
      $this->activeLock = NULL;
    }
    // Report health only after the database accepted the heartbeat, so the
    // container turns unhealthy when the worker cannot record its state.
    if (getenv('FLAT_VIZ_HEALTH_FILE')) file_put_contents(getenv('FLAT_VIZ_HEALTH_FILE'), (string) (time() + 30));
  }

  /** Records a failed attempt with its backoff; returns the new state. */
  public function recordFailure(string $key): array {
    $state = \Drupal::keyValue('flat_media_visualization');
    $failures = (int) ($state->get($key, [])['failures'] ?? 0) + 1;
    $retry = time() + self::retryDelay($failures);
    // Until retry_at, request() reports failure and does not enqueue again.
    $record = ['status' => 'failed', 'failures' => $failures, 'retry_at' => $retry,
      'expires' => $retry, 'queued_at' => time()];
    $state->set($key, $record);
    return $record;
  }

  /**
   * Schedules a failed item for retry: returns its delay, or NULL when done.
   *
   * NULL means the item succeeded or used up its attempts and must be deleted.
   */
  public function scheduleRetry(string $key, string $queue, $itemId): ?int {
    $state = \Drupal::keyValue('flat_media_visualization');
    $current = $state->get($key);
    if (($current['status'] ?? '') !== 'failed' || ($current['failures'] ?? 0) >= self::maxAttempts()) return NULL;
    $retry = (int) ($current['retry_at'] ?? time());
    // The retained item is the retry; views must not enqueue a duplicate.
    $state->set($key, ['expires' => $retry + self::TIMEOUT + 120, 'retry_item' => $queue . ':' . $itemId] + $current);
    return max(1, $retry - time());
  }

  /**
   * Decides whether a claimed item runs now (0), later (seconds) or never (NULL).
   *
   * Items for sources whose retry is not yet due are duplicates (or wait for
   * their cooldown) and are dropped; request() enqueues again once it is due.
   */
  public function admit(string $key, string $queue, $itemId): ?int {
    $state = \Drupal::keyValue('flat_media_visualization');
    $current = $state->get($key);
    if (($current['status'] ?? '') !== 'failed') return 0;
    $wait = (int) ($current['retry_at'] ?? 0) - time();
    if ($wait > 0) return ($current['retry_item'] ?? NULL) === $queue . ':' . $itemId ? $wait : NULL;
    // Show the retry as in progress rather than failed.
    $state->set($key, ['status' => 'pending', 'expires' => time() + self::TIMEOUT + 120,
      'queued_at' => time(), 'background' => FALSE, 'failures' => (int) ($current['failures'] ?? 0)]);
    return 0;
  }

  private function jobs() {
    return \Drupal::keyValue('flat_media_visualization_jobs');
  }

  /** Records that this worker process owns a claimed queue item. */
  public function startJob(string $queue, object $item): void {
    $this->job = ['queue' => $queue, 'item_id' => $item->item_id,
      'key' => $item->data['key'] ?? NULL, 'owner' => $this->owner];
    $this->renewJob();
  }

  /** Forgets a job that ended normally; abandoned jobs are recovered later. */
  public function finishJob(): void {
    if ($this->job) $this->jobs()->delete($this->job['queue'] . ':' . $this->job['item_id']);
    $this->job = NULL;
  }

  private function renewJob(): void {
    $this->jobs()->set($this->job['queue'] . ':' . $this->job['item_id'], ['until' => time() + self::LEASE] + $this->job);
  }

  /**
   * Requeues delayed items and items of workers that stopped mid-job.
   *
   * Core's database queue only claims items with expire = 0 and resets
   * delayed or expired claims during system cron, which may run hourly.
   * A job whose worker stopped renewing it counts as a failed attempt.
   *
   * @param \Drupal\Core\Queue\QueueInterface[] $queues
   *   Queues keyed by name.
   */
  public function recoverJobs(array $queues): void {
    $jobs = $this->jobs();
    foreach ($jobs->getAll() as $id => $job) {
      if (($job['owner'] ?? NULL) === $this->owner || ($job['until'] ?? 0) >= time()) continue;
      $queue = $queues[$job['queue'] ?? ''] ?? NULL;
      if (!$queue) continue;
      $item = (object) ['item_id' => $job['item_id']];
      if (!empty($job['key'])) {
        $this->recordFailure($job['key']);
        $delay = $this->scheduleRetry($job['key'], $job['queue'], $job['item_id']);
        $delay === NULL ? $queue->deleteItem($item) : $queue->delayItem($item, $delay);
      }
      else {
        $queue->releaseItem($item);
      }
      $work = $job['work'] ?? '';
      if (preg_match('@/flat-viz-[0-9a-f]{64}\.work-[0-9a-f]{16}$@', $work) && is_dir($work)) {
        \Drupal::service('file_system')->deleteRecursive($work);
      }
      $jobs->delete($id);
      \Drupal::logger('flat_media_visualization')->warning('Recovered visualization job @id abandoned by a stopped worker.', ['@id' => $id]);
    }
    $names = array_keys(array_filter($queues, static fn($queue) => $queue instanceof DatabaseQueue));
    if ($names) {
      \Drupal::database()->update(DatabaseQueue::TABLE_NAME)
        ->fields(['expire' => 0])
        ->condition('name', $names, 'IN')
        ->condition('expire', 0, '<>')
        ->condition('expire', time(), '<')
        ->execute();
    }
  }

  /** Keep liveness fresh during quiet source reads and long conversions. */
  private function runProcess(Process $process, ?callable $callback = NULL): void {
    $process->start($callback);
    $nextHeartbeat = 0;
    try {
      while ($process->isRunning()) {
        $process->checkTimeout();
        if (time() >= $nextHeartbeat) {
          $this->heartbeat(TRUE);
          $nextHeartbeat = time() + 10;
        }
        usleep(100000);
      }
      $process->wait();
      if (!$process->isSuccessful()) throw new \Symfony\Component\Process\Exception\ProcessFailedException($process);
    }
    finally {
      if ($process->isRunning()) $process->stop(1);
    }
  }

  private function publish(string $work, array $names, FileInterface $file, string $key): void {
    \Drupal::entityTypeManager()->getStorage('file')->resetCache([$file->id()]);
    $fresh = File::load($file->id());
    if (!$fresh || $this->key($fresh) !== $key) throw new \RuntimeException('Source changed during generation.');
    $targets = [];
    foreach ($names as $name) {
      $target = $this->artifact($key, $file, $name);
      if ($target === NULL) { $targets = []; break; }
      $targets[$name] = $target;
    }
    $this->artifactStorage->publish($work, $names, $targets, $key);
  }

  /**
   * Generates derivatives for one queue item.
   *
   * @return string
   *   'ready', 'failed' (a failed attempt was recorded), or 'skipped' when
   *   the item is obsolete because its source was deleted or replaced.
   */
  public function generate(array $item): string {
    $file = File::load($item['fid']);
    if (!$file || $this->key($file) !== $item['key']) return 'skipped';
    $key = $item['key'];
    $lock = \Drupal::lock();
    // A short lease renewed by heartbeats: a killed worker's lock lapses
    // quickly instead of blocking this source for the whole job timeout.
    if (!$lock->acquire('flat-viz-generate:' . $key, self::LEASE)) {
      throw new DelayedRequeueException(60, 'Generation already running.');
    }
    $this->activeLock = 'flat-viz-generate:' . $key;
    $work = NULL;
    $started = microtime(TRUE);
    $this->heartbeat(TRUE);
    try {
      if ($this->status($key, $file)['status'] === 'ready') {
        // Clear a pending or failed record left by a duplicate or recovery.
        \Drupal::keyValue('flat_media_visualization')->delete($key);
        return 'ready';
      }
      $maxBytes = (int) Settings::get('flat_visualization_max_source_bytes', 2147483648);
      $stageTimeout = (int) Settings::get('flat_visualization_stage_timeout', 300);
      if ($maxBytes < 1 || $stageTimeout < 1 || $stageTimeout >= self::TIMEOUT) {
        throw new \RuntimeException('Invalid visualization staging limits.');
      }
      if ($file->getSize() > $maxBytes) throw new \RuntimeException('Source exceeds configured byte limit.');
      // Scratch space is independent of the optional persistent cache. It is
      // local to the worker, private, and removed even when generation fails.
      $root = Settings::get('flat_visualization_work_path', sys_get_temp_dir());
      $work = rtrim($root, '/') . '/flat-viz-' . $key . '.work-' . bin2hex(random_bytes(8));
      if (!mkdir($work, 0700)) throw new \RuntimeException('Cannot create work directory.');
      // Lets recovery remove the staged source if this worker is killed.
      if ($this->job) $this->job['work'] = $work;
      $source = $work . '/source';
      $module = \Drupal::service('extension.list.module')->getPath('flat_media_visualization');
      // A parent-enforced timeout covers blocking fopen/read calls in wrappers.
      // Bootstrap the same site to use its configured trusted Fedora reader.
      $stage = new Process([
        Settings::get('flat_visualization_drush', 'drush'),
        '--root=' . DRUPAL_ROOT,
        '--uri=' . \Drupal::request()->getSchemeAndHttpHost() . \Drupal::request()->getBasePath(),
        'php:script', DRUPAL_ROOT . '/' . $module . '/scripts/stage.php',
      ], DRUPAL_ROOT, [
        'FLAT_VIZ_SOURCE_FID' => (string) $file->id(),
        'FLAT_VIZ_SOURCE_DESTINATION' => $source,
      ]);
      $stage->setTimeout($stageTimeout);
      $this->runProcess($stage);
      $process = new Process([
        Settings::get('flat_visualization_python', 'python3'),
        DRUPAL_ROOT . '/' . $module . '/scripts/generate.py', $source, $work,
        '--ffmpeg', Settings::get('flat_visualization_ffmpeg', 'ffmpeg'),
        '--ffprobe', Settings::get('flat_visualization_ffprobe', 'ffprobe'),
        '--cache-key', $key,
      ]);
      $remaining = self::TIMEOUT - (microtime(TRUE) - $started);
      if ($remaining <= 0) throw new \RuntimeException('Visualization job timed out.');
      $process->setTimeout($remaining);
      $stdout = '';
      $published = FALSE;
      $this->runProcess($process, function ($type, $chunk) use (&$stdout, &$published, $work, $file, $key) {
        if ($type !== Process::OUT) return;
        $stdout .= $chunk;
        if (!$published && str_contains($stdout, "WAVEFORM_READY\n")) {
          $this->publish($work, ['peaks.json', 'peaks.json.gz', 'waveform.json'], $file, $key);
          $published = TRUE;
          $this->notify($key, 'waveform', 'ready');
        }
      });
      unlink($source);
      $this->publish($work, ['spectrogram.json', 'spectrogram.json.gz', 'manifest.json'], $file, $key);
      \Drupal::keyValue('flat_media_visualization')->delete($key);
      $this->notify($key, 'spectrogram', 'ready');
      $this->removePrevious($file, $key);
      return 'ready';
    }
    catch (\Throwable $error) {
      $this->recordFailure($key);
      $this->notify($key, 'all', 'failed');
      \Drupal::logger('flat_media_visualization')->error('Generation failed for file @fid: @error', ['@fid' => $file->id(), '@error' => $error->getMessage()]);
      return 'failed';
    }
    finally {
      if ($work && is_dir($work)) \Drupal::service('file_system')->deleteRecursive($work);
      $this->activeLock = NULL;
      $lock->release('flat-viz-generate:' . $key);
      $this->heartbeat();
    }
  }

  /**
   * Removes the private derivative directory of a source's previous version.
   *
   * Keys change with the source bytes or VERSION; source-adjacent artifacts
   * use fixed names and are overwritten instead.
   */
  private function removePrevious(FileInterface $file, string $key): void {
    try {
      if ($this->sourceCacheLocator->prefix($file) !== NULL || !Settings::get('file_private_path')) return;
      $published = \Drupal::keyValue('flat_media_visualization_published');
      $previous = $published->get($file->id());
      $published->set($file->id(), $key);
      if (is_string($previous) && $previous !== $key) $this->removeDirectory($previous);
    }
    catch (\Throwable $error) {
      // Generation succeeded; cleanup problems must not count as failures.
      \Drupal::logger('flat_media_visualization')->warning('Cannot record visualization cache @key: @error', ['@key' => $key, '@error' => $error->getMessage()]);
    }
  }

  /** Removes a source's private derivatives when its file entity is deleted. */
  public function forget(FileInterface $file): void {
    $published = \Drupal::keyValue('flat_media_visualization_published');
    $key = $published->get($file->id());
    $published->delete($file->id());
    if (is_string($key)) {
      \Drupal::keyValue('flat_media_visualization')->delete($key);
      $this->removeDirectory($key);
    }
  }

  private function removeDirectory(string $key): void {
    if (!preg_match('/^[0-9a-f]{64}$/', $key) || !Settings::get('file_private_path')) return;
    $directory = $this->directory($key);
    try {
      if (is_dir($directory)) \Drupal::service('file_system')->deleteRecursive($directory);
    }
    catch (\Throwable $error) {
      \Drupal::logger('flat_media_visualization')->warning('Cannot remove old visualizations @dir: @error', ['@dir' => $directory, '@error' => $error->getMessage()]);
    }
  }
}
