<?php

namespace Drupal\flat_media_visualization;

use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Site\Settings;
use Drupal\file\FileInterface;
use GuzzleHttp\ClientInterface;

/** Resolves an optional cache directory alongside an archive source file. */
final class SourceCacheLocator {

  /** @var array<string, string|null> */
  private array $prefixes = [];

  public function __construct(
    private readonly FileSystemInterface $fileSystem,
    private readonly ClientInterface $httpClient,
    private readonly LoggerChannelInterface $logger,
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Returns an archive-local cache directory, or NULL for the private default.
   *
   * The endpoint is deliberately opt-in. Its response is only accepted below a
   * configured mounted root, so an endpoint mistake cannot cause arbitrary
   * writes by the worker.
   */
  public function prefix(FileInterface $file): ?string {
    $cacheKey = $file->id() . ':' . $file->getFileUri() . ':' . $file->getChangedTime();
    if (array_key_exists($cacheKey, $this->prefixes)) return $this->prefixes[$cacheKey];
    if ($this->setting('flat_visualization_cache_location', 'private') !== 'source') {
      return NULL;
    }
    try {
      $source = $this->sourcePath($file);
      $roots = $this->setting('flat_visualization_source_cache_roots', []);
      if (!is_array($roots) || !$roots) throw new \RuntimeException('Set flat_visualization_source_cache_roots when using source cache storage.');
      $parent = realpath(dirname($source));
      if ($parent === FALSE || !$this->withinRoots($parent, $roots)) {
        throw new \RuntimeException('The resolved source path is not beneath an allowed cache root.');
      }
      $subdirectory = (string) $this->setting('flat_visualization_source_cache_subdirectory', 'Streaming');
      if ($subdirectory === '' || str_contains($subdirectory, '..') || str_contains($subdirectory, '/') || str_contains($subdirectory, '\\')) {
        throw new \RuntimeException('The source cache subdirectory must be one directory name.');
      }
      return $this->prefixes[$cacheKey] = $parent . '/' . $subdirectory . '/' . basename($source);
    }
    catch (\Throwable $error) {
      // Source placement is an optimisation. Preserve availability and never
      // expose a physical path in an HTTP response.
      $this->logger->warning('Using private visualization cache for file @fid: @error', ['@fid' => $file->id(), '@error' => $error->getMessage()]);
      return $this->prefixes[$cacheKey] = NULL;
    }
  }

  private function sourcePath(FileInterface $file): string {
    $local = $this->fileSystem->realpath($file->getFileUri());
    if ($local !== FALSE && is_file($local)) return $local;
    $endpoint = (string) $this->setting('flat_visualization_source_path_endpoint', '');
    if ($endpoint === '') throw new \RuntimeException('Configure flat_visualization_source_path_endpoint for non-local source files.');
    $uri = $file->getFileUri();
    $url = strtr($endpoint, [
      '{uri}' => rawurlencode($uri),
      '{path}' => rawurlencode(ltrim(preg_replace('@^[a-z]+://@', '', $uri), '/')),
    ]);
    // Headers can contain API credentials, so they are deliberately settings.php-only.
    $headers = Settings::get('flat_visualization_source_path_headers', []);
    if (!is_array($headers)) throw new \RuntimeException('Source path endpoint headers must be an array.');
    $response = $this->httpClient->request('GET', $url, [
      'headers' => $headers,
      'timeout' => 5,
      'connect_timeout' => 2,
      'http_errors' => TRUE,
    ]);
    $body = trim((string) $response->getBody());
    $decoded = json_decode($body, TRUE);
    if (is_array($decoded)) {
      $field = (string) $this->setting('flat_visualization_source_path_json_field', 'path');
      $body = $decoded[$field] ?? '';
    }
    if (!is_string($body) || $body === '' || $body[0] !== '/') throw new \RuntimeException('Source path endpoint did not return an absolute path.');
    return $body;
  }

  /** @param array<int, string> $roots */
  private function withinRoots(string $path, array $roots): bool {
    foreach ($roots as $root) {
      $resolved = is_string($root) ? realpath($root) : FALSE;
      if ($resolved !== FALSE && ($path === $resolved || str_starts_with($path, $resolved . '/'))) return TRUE;
    }
    return FALSE;
  }

  /** Site settings override the administrator-managed module configuration. */
  private function setting(string $name, mixed $default): mixed {
    $override = Settings::get($name, NULL);
    return $override ?? $this->configFactory->get('flat_media_visualization.settings')->get($name) ?? $default;
  }

}
