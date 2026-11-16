# Server-generated media visualizations

The shared Drupal module prepares a waveform and a deliberately coarse mono
spectrogram after ingest, during an administrator backfill, or when either viewer
first requests an uncached recording. Playback continues
through the real audio/video element. With push enabled, the browser waits on a resource-scoped readiness stream and
loads derivatives when ready; server errors offer Retry, without silently falling
back to decoding a large source file.

## Install and deploy

1. Install `ffmpeg` (including `ffprobe`), Python 3 and NumPy in the Drupal image.
   Alpine: `apk add --no-cache ffmpeg python3 py3-numpy`.
   Debian/Ubuntu: `apt-get install ffmpeg python3 python3-numpy`.
   Persist these dependencies in the image Dockerfile; an install in a running
   container disappears when the container is recreated.
2. Copy `flat_media_visualization` alongside `flat_annotation_viewer` and
   `flat_media_player` in `web/modules/custom`.
3. Install Drush and make it available on the worker's PATH. Source staging uses
   a separate Drupal/Drush process so a blocked remote stream can be terminated.
   Configure `$settings['file_private_path']` to a writable directory outside the
   web root for persistent caching. If cache writes are unavailable, generation
   still proceeds using the temporary-result fallback described below.
   Optional executable overrides in `settings.php`:
   `$settings['flat_visualization_python']`, `flat_visualization_ffmpeg`,
   `flat_visualization_ffprobe` (default: `python3`, `ffmpeg`, `ffprobe`).
   Set `$settings['flat_visualization_drush']` to an absolute Drush executable
   path if it is not available on PATH. The child process bootstraps the same
   Drupal root and site URI; use the correct `--uri` when running multisite queues.
   Source staging defaults to 2 GiB and 300 seconds, configurable via
   `$settings['flat_visualization_max_source_bytes']` and
   `$settings['flat_visualization_stage_timeout']`. The timeout must be positive
   and below 3600 seconds. Oversized file metadata is rejected before copying;
   actual copied bytes are also limited even if metadata is inaccurate. A timed
   out or failed staging job has its partial working directory removed.
   The worker stages and decodes recordings in its system temporary directory.
   Set `$settings['flat_visualization_work_path']` to another writable directory
   outside the web root if needed. This scratch directory need not be shared
   with Drupal's web container; it must have space for the staged source and
   generated derivatives.
4. Use the `tla-site-template` Dockerfile, Compose file and worker scripts under
   `drupal/rootfs`. Both profiles include a separate worker using the Drupal
   image and the same site storage/secrets. Install all three modules, including
   their bundled JS files and `libraries.yml`, in the image or custom-module
   volume shared by **both** containers.
5. Build the image, enable the modules and start the worker. From the template
   root, with the site's supporting services running:

   ```sh
   docker compose --profile prod build drupal-prod
   docker compose --profile prod up -d --no-deps drupal-prod
   docker compose --profile prod exec -T drupal-prod drush en flat_media_visualization flat_annotation_viewer flat_media_player -y
   docker compose --profile prod exec -T drupal-prod drush cr
   docker compose --profile prod up -d --no-deps visualization-worker-prod
   docker compose --profile prod logs --tail=50 visualization-worker-prod
   ```

   For development replace `prod` with `dev`. The supervised worker keeps Drupal
   bootstrapped while idle, checks both queues once per second, and refreshes its
   health heartbeat every ten seconds. It restarts after each job or five idle
   minutes to refresh configuration and discard cached state. Viewer requests
   take priority over bulk work. Visualization generation does not require a
   cron entry.
   Defaults are one CPU, 1 GiB RAM, no additional swap, and 128 processes/threads.
   Override `VISUALIZATION_WORKER_CPUS` and `VISUALIZATION_WORKER_MEMORY` as needed.
   No web server or PHP-FPM runs inside the worker container.
6. Optionally prepare existing media before visitors open it:

   ```sh
   docker compose --profile prod exec -T visualization-worker-prod drush php:script web/modules/custom/flat_media_visualization/scripts/backfill.php
   ```

   This only queues work; the running worker processes it. The scan resumes from
   its saved media ID, reuses existing caches and stops on enqueue errors. Set
   `FLAT_VIZ_BACKFILL_RESET=1` on the command to rescan from the beginning.
   New/updated media and updated audio/video file entities queue preparation
   automatically. Viewer requests take priority over queued bulk work, but do
   not interrupt an already running conversion.

A cold recording still needs source staging and decoding; this cannot guarantee
an instant first display. Pre-generation removes that wait for ordinary visits.
Waveform files are published after the first decoding pass, before the separate
spectrogram pass finishes. With Mercure enabled, the browser subscribes to readiness events for the requested media version. Without push, it polls each requested view every second.
Failures are logged and retried by the worker after 60 seconds and then five
minutes, without waiting for cron. After three failed attempts a recording is
not prepared again for a day, even when viewed, unless its file changes. Set
`$settings['flat_visualization_max_attempts']` (default 3) and
`$settings['flat_visualization_failure_cooldown']` (seconds, default 86400) to
change this. If a worker stops mid-job, the next worker process requeues the
job after about two minutes and counts it as a failed attempt. A missing worker
produces an actionable error after 30 seconds instead of indefinite preparation.
Each conversion has a one-hour budget including staging. Monitor cache disk use:
the worker resource limits do not cap retained cache storage.

Both APIs attach `visualization_url` to each source location; the annotation
resolver preserves it in EAF media descriptors. Data is tied to the exact file,
not a node-wide peaks URL that could belong to another recording. Existing API
responses without this field retain the legacy browser path.

## Format and resource use

- Mono audio at 16 kHz; only the first audio track is used for video.
- Waveform: 100 min/max pairs per second, normalized floating-point values,
  plus duration in seconds.
- Spectrogram: 20 time slices per second, 128 linear-frequency bins over 0–8 kHz;
  intensities are 8-bit values covering −100 to −20 dBFS. A Hann-windowed FFT is
  pooled into the display bins. This is intended for broad speech/sound patterns,
  not detailed acoustic measurement. Zooming cannot recover finer detail.
- Spectrogram JSON shape: `[channel][time slice][frequency bin]`, compatible with
  WaveSurfer's `frequenciesDataUrl`. Gzip variants are generated and served when
  accepted. The browser downloads spectral data once per component load and
  reuses a local blob on redraw, instead of redownloading on each zoom.
- Decoding/FFT processing streams in small blocks; the full PCM recording is
  never kept in memory. Disk must accommodate one staged source per worker plus
  cached derivatives. Input recordings are currently limited to four hours.
- Video audio offsets are padded against the media timeline, with silence through
  the video end. Source format duration is used consistently for both derivatives.

## Cache and access

Results live under `private://flat-visualizations`, keyed by file UUID, URI, size,
changed time, local modification time (when available), and generator version.
Files are published by atomic rename, with a separate readiness marker for each
phase. Concurrent requests are deduplicated; a foreground request can promote a
background job. Failures can be requested again after 60 seconds; abandoned queue
state expires after the one-hour job budget plus two minutes. A source change creates a new key. If remote bytes are replaced without a
Drupal file update, resave the file entity to invalidate its derivative cache.

### Read-only or unavailable cache storage

Cache reads do not create directories or require write access. Existing cached
visualizations remain usable when their storage becomes read only. If private
storage is unconfigured, or writing private/source-adjacent cache files fails,
the worker still generates both views. It retains compressed results in Drupal's
expiring key/value storage for one hour after publication; the web container
loads them through the same access-checked endpoints. Both containers already
share this storage, so no additional shared filesystem mount is required.

The waveform is available before the spectrogram completes in fallback mode too.
If a later cache write fails, both phases are retained in temporary storage.
When these results expire, the next viewer request queues generation again.
This fallback increases database/storage traffic for generated recordings; making
the persistent cache writable remains preferable for repeated viewing. Expired
entries are removed by Drupal's normal expiring-store garbage collection.

Generation still needs writable local scratch space for source staging and
FFmpeg output. Scratch files are private and removed after success or failure.
The fallback does not require write access to the archive or persistent cache.

### Optional source-adjacent cache

Private storage is the default. A site may instead place each cache beside the
physical source file, for example:

```
/archive-data/collection_one/bundle_24/my_video.mpeg
/archive-data/collection_one/bundle_24/Streaming/my_video.mpeg.peaks.json
/archive-data/collection_one/bundle_24/Streaming/my_video.mpeg.spectrogram.json
/archive-data/collection_one/bundle_24/Streaming/my_video.mpeg.visualization.json
```

The last file stores the source cache key. When the source changes, old flat
files are treated as unavailable until the worker replaces them, so stale data
is never served. The generated files are still served only through the
visualization controller, which applies the source media's normal Drupal access
checks. Ensure the mounted archive root is outside the web root and is writable
by the worker's `nginx` user.

Configure this at **Configuration → FLAT → FLAT Media Visualization**
(`/admin/config/flat/media-visualization`) after mounting the archive into
**both** the Drupal and worker containers. These are container paths: if the
host archive is mounted as `/mnt/vfs1` in the containers, configure `/mnt/vfs1`,
not its host mount path. The equivalent settings.php keys below override values
saved on the configuration page:

```php
$settings['flat_visualization_cache_location'] = 'source';
$settings['flat_visualization_source_cache_roots'] = ['/archive-data'];
$settings['flat_visualization_source_cache_subdirectory'] = 'Streaming';
```

For sources already local to the container (including `derivative://` files),
their real path is used. For `fedora://` sources, configure an internal path
lookup API. Its URL may use `{uri}` for the URL-encoded complete Drupal URI and
`{path}` for the URL-encoded path without its URI scheme:

```php
$settings['flat_visualization_source_path_endpoint'] = 'http://fedora-path-api/physical-path?uri={uri}';
// The response can be a plain absolute path or JSON such as {"path":"/archive-data/..."}.
$settings['flat_visualization_source_path_json_field'] = 'path'; // Default.
```

If the lookup API needs credentials, provide request headers through
`flat_visualization_source_path_headers`; keep secrets in the site's normal
secret/environment configuration rather than committing them. A returned path
is accepted only when it resolves under `flat_visualization_source_cache_roots`.
If lookup, mounting, or validation fails, the module logs the reason and safely
uses Drupal private storage instead.

The endpoint checks the source node, media, file download access and the media's
relationship to that node on every request, including ready artifacts. Normal
Drupal private-file download routes are denied for this directory. Responses are
private/no-store; server disk caching is shared without making the data public.
Source staging uses `flat_permissions.fedora_reader` when available; otherwise
it reads through the site's normal stream wrappers and storage credentials.
The Drush queue worker must be able to read the source files in either case.

When a source is regenerated under a new cache key, or its file entity is
deleted, the worker or Drupal removes the previous private derivative directory.
Directories from before this cleanup existed, and source-adjacent results, are
retained. Administrators can remove unused cache folders when needed; missing
results regenerate on demand. Avoid deleting a `.work-*` directory belonging to
an active worker.

## Verification

In a source checkout with Drupal's Composer dependencies installed, run
`php tests/worker-idle.php` from this module directory. It uses virtual time to
check idle polling, heartbeat cadence, periodic recycling, queue priority,
retry backoff, the attempt limit and recovery of stopped jobs without a live
site.

The GitHub source distribution intentionally excludes local test files. After
installing on your site, verify:

- Both viewer APIs return the expected media and annotation data.
- Public recordings generate derivatives through the queue as the PHP-FPM user.
- Restricted recordings are denied to anonymous and unauthorized users on the
  status, peaks and spectrogram routes as well as the viewer APIs.
- Ready derivatives use private/no-store responses; stale version URLs fail and
  direct private-file download paths cannot bypass the controller.
- Oversized sources fail without leaving staged files, and stalled staging
  processes time out and release their locks.
- Waveform/spectrogram toggles, zoom, seeking, media switching and fullscreen
  behave correctly in the browser.

Check the [root deployment prerequisites](../README.md#drupal-deployment) before
using Fedora sources. FLAT Permissions and its trusted FedoraReader service are
optional for both viewers and the visualization worker.

## Push readiness

When `flat_browser.push` is enabled, a pending status response supplies a
short-lived, subscribe-only resource token after the existing node, media and
file-download access checks, including for anonymous viewers of public media.
The viewer keeps it in memory and opens a streaming fetch with an Authorization
header. The generation worker queues state-only waveform/spectrogram readiness
or failure events. It never publishes derivative bytes or source paths.

Waveform and spectrogram panels share their resource stream. Initial and
post-connect/reconnect snapshots recover completion races. Healthy connections
make no repeated status requests. Closing or changing the active media cancels
the subscription, and fetching the final data rechecks access. No collection
browser pane or tree is reloaded by these events.

Enable `FLAT_PUSH_ENABLED=true` in the visualization worker as well as the web
and push worker containers; the supplied `docker-compose.yml` does so for every Drupal-based service.
The producer only queues events and does not need the hub signing key. Legacy
polling is retained for servers that do not provide a push descriptor. Shared
client source is `shared/visualization.mjs` and `shared/visualization-push.mjs` in
the viewer project; rebuild both Vue applications and update their versioned
module assets when changing it.
