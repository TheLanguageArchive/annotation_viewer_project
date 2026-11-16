<?php
/** Queue existing media, with a resumable cursor and low priority. CLI only. */
if (PHP_SAPI !== 'cli') throw new \RuntimeException('CLI only.');
$state = \Drupal::keyValue('flat_media_visualization');
if (getenv('FLAT_VIZ_BACKFILL_RESET') === '1') $state->delete('backfill_cursor');
$cursor = (int) $state->get('backfill_cursor', 0);
$count = 0;
while ($ids = \Drupal::entityQuery('media')->accessCheck(FALSE)->condition('mid', $cursor, '>')->sort('mid')->range(0, 100)->execute()) {
  foreach (\Drupal\media\Entity\Media::loadMultiple($ids) as $media) {
    _flat_media_visualization_enqueue_media($media, TRUE);
    $cursor = (int) $media->id();
    $state->set('backfill_cursor', $cursor);
    $count++;
  }
  \Drupal::entityTypeManager()->getStorage('media')->resetCache();
  \Drupal::entityTypeManager()->getStorage('file')->resetCache();
}
echo "Inspected $count media; backfill cursor $cursor. Cached files are reused.\n";
