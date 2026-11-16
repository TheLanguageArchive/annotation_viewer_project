<?php

namespace Drupal\flat_media_visualization;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreExpirableInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/** Keeps results available when persistent cache storage is read only. */
final class ArtifactStorage {

  const RETENTION = 3600;

  public function __construct(
    private readonly KeyValueStoreExpirableInterface $transient,
    private readonly TimeInterface $time,
    private readonly LoggerInterface $logger,
  ) {}

  /** Read a small readiness marker without creating any directories. */
  public function metadata(string $key, string $name, ?string $path): ?array {
    $json = $this->transient->get($key . ':' . $name);
    if ($json === NULL && $path && is_file($path)) $json = file_get_contents($path);
    return $json === NULL ? NULL : json_decode($json, TRUE, 512, JSON_THROW_ON_ERROR);
  }

  /** Publish files atomically, or retain compressed results for one hour. */
  public function publish(string $work, array $names, array $targets, string $key): void {
    // Once a phase uses transient storage, keep the following phase there too.
    if ($targets && !$this->transient->has($key . ':waveform.json')) {
      try {
        foreach ($names as $name) {
          $target = $targets[$name];
          $parent = dirname($target);
          if (!is_dir($parent) && !@mkdir($parent, 0700, TRUE) && !is_dir($parent)) {
            throw new \RuntimeException('Cannot create the visualization cache directory.');
          }
          // The work directory can be on a different filesystem. Copy to a
          // private sibling before renaming; publish readiness markers last.
          $temporary = $target . '.tmp-' . bin2hex(random_bytes(8));
          try {
            if (!@copy($work . '/' . $name, $temporary) || !@chmod($temporary, 0600) || !@rename($temporary, $target)) {
              throw new \RuntimeException('Cannot write visualization cache files.');
            }
          }
          finally { if (is_file($temporary)) @unlink($temporary); }
        }
        return;
      }
      catch (\RuntimeException $error) {
        $this->logger->warning('Using temporary database visualization results: @error', ['@error' => $error->getMessage()]);
      }
    }

    // Retain both phases if the spectrum write fails after a disk-backed
    // waveform. Work files stay intact until the entire job has finished.
    // Store only compressed bulk data; status polling reads tiny markers.
    $ttl = self::RETENTION + max(0, $this->time->getCurrentTime() - $this->time->getRequestTime());
    foreach (['peaks.json.gz', 'waveform.json', 'spectrogram.json.gz', 'manifest.json'] as $name) {
      if (!is_file($work . '/' . $name)) continue;
      $data = file_get_contents($work . '/' . $name);
      if ($data === FALSE) throw new \RuntimeException('Cannot read generated visualization data.');
      $this->transient->setWithExpire($key . ':' . $name, $data, $ttl);
    }
  }

  /** Serve through the controller's existing source-media access checks. */
  public function response(string $key, string $name, ?string $path, bool $gzip, array $headers): Response {
    $data = $this->transient->get($key . ':' . $name . '.gz');
    if ($data !== NULL) {
      if ($gzip) $headers['Content-Encoding'] = 'gzip';
      else {
        $data = gzdecode($data);
        if ($data === FALSE) throw new \RuntimeException('Invalid temporary visualization data.');
      }
      return new Response($data, 200, $headers);
    }
    if (!$path) throw new \RuntimeException('Visualization data has expired.');
    if ($gzip && is_file($path . '.gz')) {
      $path .= '.gz';
      $headers['Content-Encoding'] = 'gzip';
    }
    return new BinaryFileResponse($path, 200, $headers, FALSE);
  }

}
