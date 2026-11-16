<?php

namespace Drupal\flat_media_visualization;

/** Wait for one job without repeatedly bootstrapping Drupal while idle. */
if (PHP_SAPI !== 'cli') throw new \RuntimeException('CLI only.');
if (!\Drupal::hasService('flat_media_visualization.generator')) throw new \RuntimeException('Enable flat_media_visualization and rebuild Drupal caches.');
$generator = \Drupal::service('flat_media_visualization.generator');
$state = \Drupal::keyValue('flat_media_visualization');
$queues = [];
foreach (['flat_media_visualization', 'flat_media_visualization_background'] as $name) {
  $queues[$name] = \Drupal::queue($name);
  $queues[$name]->createQueue();
}
// Periodically refresh Drupal configuration/services even when no jobs arrive.
// Use monotonic time so wall-clock adjustments cannot prevent recycling.
$deadline = hrtime(TRUE) + 300 * 1000000000;
$nextHeartbeat = 0;
while (($now = hrtime(TRUE)) < $deadline) {
  if ($now >= $nextHeartbeat) {
    $generator->heartbeat();
    // Return due retries and jobs of stopped workers to the queues without
    // waiting for system cron, which is the only other place that does so.
    $generator->recoverJobs($queues);
    $nextHeartbeat = $now + 10 * 1000000000;
  }
  foreach ($queues as $name => $queue) {
    $item = $queue->claimItem(3720);
    if (!$item) continue;
    $key = $item->data['key'];
    // Until finishJob(), a worker that dies leaves a record that another
    // worker process recovers (as a failed attempt) once its lease lapses.
    $generator->startJob($name, $item);
    try {
      $wait = $generator->admit($key, $name, $item->item_id);
      if ($wait === NULL) {
        // A duplicate of a scheduled retry, or a source cooling down after
        // repeated failures. Views queue it again once a retry is due.
        $queue->deleteItem($item);
        echo 'Visualization job skipped for file ' . $item->data['fid'] . " until its retry is due.\n";
      }
      elseif ($wait > 0) {
        $queue->delayItem($item, $wait);
      }
      else {
        $outcome = $generator->generate($item->data);
        $delay = $outcome === 'failed' ? $generator->scheduleRetry($key, $name, $item->item_id) : NULL;
        if ($delay !== NULL) {
          $failures = $state->get($key, [])['failures'] ?? 1;
          $queue->delayItem($item, $delay);
          fwrite(STDERR, "Visualization failed; retrying in $delay seconds (attempt $failures).\n");
        }
        else {
          $queue->deleteItem($item);
          $failures = $state->get($key, [])['failures'] ?? 0;
          $outcome = $outcome === 'failed' ? "failed after $failures attempts" : ($outcome === 'skipped' ? 'skipped (source changed)' : 'finished');
          echo 'Visualization job ' . $outcome . ' for file ' . $item->data['fid'] . ".\n";
        }
      }
    }
    catch (\Drupal\Core\Queue\DelayedRequeueException $error) {
      $queue->delayItem($item, max(1, $error->getDelay()));
    }
    // Unexpected errors escape before this line, so the job record remains
    // and is recovered after its lease instead of the hour-long claim.
    $generator->finishJob();
    // Restart after a job to discard entity caches and release job memory.
    // The next process checks the interactive queue before more bulk work.
    return;
  }
  sleep(1);
}
