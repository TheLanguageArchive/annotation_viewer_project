<?php

namespace Drupal\flat_annotation_viewer\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\node\NodeInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Site\Settings;
use Drupal\media\Entity\Media;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use Drupal\flat_permissions\Service\FedoraReader;
use Symfony\Component\DependencyInjection\ContainerInterface;

use Drupal\flat_annotation_viewer\EAF\Parser;
use Drupal\flat_annotation_viewer\EAF\Resolver\MediaResolver;

/**
 * Controller for the FLAT Annotation Viewer API.
 */
class AnnotationApiController extends ControllerBase {

  /**
   * Default EAF size limit; parsing needs several times this in memory.
   */
  const DEFAULT_MAX_EAF_BYTES = 20 * 1024 * 1024;

  /**
   * MIME types identifying ELAN annotation files.
   */
  const EAF_MIME_TYPES = ['text/x-eaf+xml', 'application/x-eaf+xml'];

  public function __construct(
    protected readonly ?FedoraReader $fedoraReader = NULL,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->has('flat_permissions.fedora_reader')
      ? $container->get('flat_permissions.fedora_reader')
      : NULL);
  }

  /**
   * Returns EAF data and media locations for the viewer.
   */
  public function getData(NodeInterface $node) {
    $cache_metadata = new CacheableMetadata();
    $cache_metadata->setCacheMaxAge(0);
    \Drupal::service('page_cache_kill_switch')->trigger();
    $cache_metadata->addCacheContexts(['url.path', 'user']);
    $cache_metadata->addCacheTags($node->getCacheTags());

    $node_access = $node->access('view', NULL, TRUE);
    $cache_metadata->addCacheableDependency($node_access);
    if (!$node_access->isAllowed()) {
      $response = new CacheableJsonResponse(['status' => 'error', 'message' => 'Access denied', 'accessible' => false], 403);
      $response->addCacheableDependency($cache_metadata);
    $response->headers->set('Cache-Control', 'private, no-store');
    $response->headers->set('Vary', 'Cookie, Authorization');
      $response->headers->set('Cache-Control', 'private, no-store');
      return $response;
    }

    $eaf_result = $this->getEafContent($node, $cache_metadata);
    $eaf_xml = $eaf_result['content'];
    
    $locations = [];
    


    $parent_nid = $node->hasField('field_member_of') ? $node->get('field_member_of')->target_id : NULL;
    $candidate_nids = $parent_nid ? [$parent_nid] : [$node->id()];
    if ($parent_nid) {
      $siblings = \Drupal::entityQuery('node')
        ->condition('field_member_of', $parent_nid)
        ->accessCheck(FALSE)
        ->execute();
      $candidate_nids = array_unique(array_merge($candidate_nids, array_values($siblings)));
    }

    $service_locations = [];
    $original_locations = [];

    foreach ($candidate_nids as $nid) {
      $candidate = \Drupal\node\Entity\Node::load($nid);
      if (!$candidate) continue;
      $cache_metadata->addCacheableDependency($candidate);
      $candidate_access = $candidate->access('view', NULL, TRUE);
      $cache_metadata->addCacheableDependency($candidate_access);
      if (!$candidate_access->isAllowed()) continue;
      $mids = \Drupal::entityQuery('media')
        ->condition('field_media_of', $nid)
        ->accessCheck(TRUE)
        ->execute();
      
      if (empty($mids)) continue;

      foreach (Media::loadMultiple($mids) as $media) {
        $cache_metadata->addCacheableDependency($media);
        $media_access = $media->access('view', NULL, TRUE);
        $cache_metadata->addCacheableDependency($media_access);
        if (!$media_access->isAllowed()) continue;
        
        $media_use = NULL;
        if ($media->hasField('field_media_use')) {
          $media_use_items = $media->get('field_media_use')->referencedEntities();
          if (!empty($media_use_items)) {
            foreach ($media_use_items as $term) {
              $label = $term->label();
              if (in_array($label, ['Original File', 'Service File'])) {
                $media_use = $label;
                break;
              }
            }
          } else {
            $val = $media->get('field_media_use')->value;
            if (in_array($val, ['Original File', 'Service File'])) {
              $media_use = $val;
            }
          }
        }
        
        if (!$media_use) continue;

        $source_field = $media->getSource()->getConfiguration()['source_field'] ?? NULL;
        
        if ($source_field && $media->hasField($source_field) && !$media->get($source_field)->isEmpty()) {
          $file = $media->get($source_field)->entity;
          if ($file instanceof File) {
            $cache_metadata->addCacheableDependency($file);
            $file_access = $file->access('download', NULL, TRUE);
            $cache_metadata->addCacheableDependency($file_access);
            if (!$file_access->isAllowed()) continue;
            $url = \Drupal::service('file_url_generator')->generateString($file->getFileUri());

            $mimetype = $file->getMimeType();
            
            if (in_array($mimetype, ['video/mp4', 'audio/mpeg', 'audio/wav', 'audio/x-wav', 'audio/ogg', 'video/webm', 'video/ogg'])) {
              $location = [
                'mimetype' => $mimetype,
                'url' => $url,
                'label' => $media->label(),
                'visualization_url' => \Drupal\Core\Url::fromRoute('flat_media_visualization.data', [
                  'node' => $nid, 'media' => $media->id(), 'kind' => 'status',
                ])->toString(),
              ];
              $filename = $file->getFilename();

              if ($media_use === 'Service File') {
                $service_locations[$filename] = $location;
              } elseif ($media_use === 'Original File') {
                $original_locations[$filename] = $location;
              }
            }
          }
        }
      }
    }

    // Use Service Files by default if any exist across all candidates, fallback to Original Files.
    $locations = !empty($service_locations) ? $service_locations : $original_locations;

    $response_data = [
      'pid' => $node->id(),
      'accessible' => $eaf_result['status'] === 'ok',
      'locations' => $locations,
      'annotation' => null,
    ];

    if ($eaf_result['status'] !== 'ok') {
      $status_code = $eaf_result['status'] === 'forbidden' ? 403 : 502;
      $response_data['status'] = 'error';
      $response_data['message'] = match ($eaf_result['status']) {
        'forbidden' => 'Access denied',
        'too_large' => 'The annotation file is too large to display',
        default => 'Unable to read annotation file',
      };
      $response = new CacheableJsonResponse($response_data, $status_code);
      $response->addCacheableDependency($cache_metadata);
    $response->headers->set('Cache-Control', 'private, no-store');
    $response->headers->set('Vary', 'Cookie, Authorization');
      return $response;
    }

    // Parsing and JSON encoding both handle untrusted file content: any error
    // (including TypeErrors from well-formed non-EAF XML) is a JSON error.
    try {
      if (!empty($eaf_xml)) {
        $xml_element = $this->loadEafXml($eaf_xml);
        unset($eaf_xml, $eaf_result);
        $parser = new Parser($xml_element, new MediaResolver($locations));
        $response_data['annotation'] = $parser->parse();
        unset($parser, $xml_element);
      }
      $response = new CacheableJsonResponse($response_data);
    }
    catch (\Throwable $e) {
      \Drupal::logger('flat_annotation_viewer')->error('Failed to parse EAF for node @nid: @message', [
        '@nid' => $node->id(),
        '@message' => $e->getMessage(),
      ]);
      $response = new CacheableJsonResponse([
        'pid' => $node->id(),
        'accessible' => TRUE,
        'locations' => $locations,
        'annotation' => NULL,
        'status' => 'error',
        'message' => 'Unable to parse annotation file',
      ], 502);
    }
    $response->addCacheableDependency($cache_metadata);
    $response->headers->set('Cache-Control', 'private, no-store');
    $response->headers->set('Vary', 'Cookie, Authorization');
    return $response;
  }

  /**
   * Parses EAF text without network access or PHP warnings for bad markup.
   *
   * @throws \UnexpectedValueException
   *   When the content is not well-formed XML with an ANNOTATION_DOCUMENT root
   *   containing the HEADER and TIME_ORDER sections the parser requires.
   */
  protected function loadEafXml(string $eaf_xml): \SimpleXMLElement {
    $previous = libxml_use_internal_errors(TRUE);
    try {
      $xml_element = simplexml_load_string($eaf_xml, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);
    }
    finally {
      libxml_clear_errors();
      libxml_use_internal_errors($previous);
    }
    if ($xml_element === FALSE) {
      throw new \UnexpectedValueException('Invalid EAF XML.');
    }
    if ($xml_element->getName() !== 'ANNOTATION_DOCUMENT' || !isset($xml_element->HEADER, $xml_element->TIME_ORDER)) {
      throw new \UnexpectedValueException('The annotation file is not an EAF document.');
    }
    return $xml_element;
  }

  /**
   * Returns the configured maximum EAF size in bytes.
   *
   * Parsing needs several times the file size in memory, so larger files are
   * refused before they are read. Override with the
   * flat_annotation_viewer_max_eaf_bytes setting in settings.php.
   */
  public static function maxEafBytes(): int {
    $max = (int) Settings::get('flat_annotation_viewer_max_eaf_bytes', self::DEFAULT_MAX_EAF_BYTES);
    return $max > 0 ? $max : self::DEFAULT_MAX_EAF_BYTES;
  }

  /**
   * Whether a file is an ELAN annotation file rather than another document.
   *
   * The annotation media bundle also accepts txt, doc, docx, pdf and tbt.
   */
  public static function isEafFile(FileInterface $file): bool {
    if (in_array(strtolower((string) $file->getMimeType()), self::EAF_MIME_TYPES, TRUE)) {
      return TRUE;
    }
    foreach ([$file->getFilename(), $file->getFileUri()] as $name) {
      if (is_string($name) && strtolower(pathinfo(parse_url($name, PHP_URL_PATH) ?: $name, PATHINFO_EXTENSION)) === 'eaf') {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Reads an EAF file, refusing files above the configured size.
   *
   * The stored size is checked before any bytes are read, and the read is
   * bounded so files with a missing or wrong stored size are refused too.
   *
   * @return array{status: string, content: string|null}
   */
  protected function readEafFile(FileInterface $file, string $uri): array {
    $max = self::maxEafBytes();
    $size = $file->getSize();
    if ($size !== NULL && (int) $size > $max) {
      return $this->tooLarge($file, (int) $size, $max);
    }
    $read = static fn() => @file_get_contents($uri, FALSE, NULL, 0, $max + 1);
    // Without FLAT Permissions, use the site's normal stream wrapper
    // credentials. Never retry a failed trusted read with other access.
    $content = $this->fedoraReader !== NULL
      ? $this->fedoraReader->runAs($read)
      : $read();
    if ($content === FALSE) {
      $this->getLogger('flat_annotation_viewer')->error('Unable to read EAF file @fid from @uri.', [
        '@fid' => $file->id(),
        '@uri' => $uri,
      ]);
      return ['status' => 'unavailable', 'content' => NULL];
    }
    if (strlen($content) > $max) {
      return $this->tooLarge($file, NULL, $max);
    }
    return ['status' => 'ok', 'content' => $content];
  }

  /**
   * Logs and reports an EAF file above the size limit.
   */
  private function tooLarge(FileInterface $file, ?int $size, int $max): array {
    $this->getLogger('flat_annotation_viewer')->warning('EAF file @fid (@size bytes) exceeds the @max byte annotation viewer limit.', [
      '@fid' => $file->id(),
      '@size' => $size ?? 'more than ' . $max,
      '@max' => $max,
    ]);
    return ['status' => 'too_large', 'content' => NULL];
  }

  /**
   * Loads the EAF after Drupal access checks, optionally using the Fedora reader.
   *
   * @return array{status: string, content: string|null}
   */
  protected function getEafContent(NodeInterface $node, CacheableMetadata $cache_metadata): array {
    $mids = \Drupal::entityQuery('media')
      ->condition('field_media_of', $node->id())
      ->condition('bundle', 'annotation')
      ->accessCheck(FALSE) // We check access manually below
      ->execute();
    
    if (!empty($mids)) {
      $has_forbidden = false;
      foreach (Media::loadMultiple($mids) as $media) {
        $cache_metadata->addCacheableDependency($media);
        $source_field = $media->getSource()->getConfiguration()['source_field'] ?? 'field_media_file';
        if (!$media->hasField($source_field) || $media->get($source_field)->isEmpty()) {
          continue;
        }
        $file = $media->get($source_field)->entity;
        // Only ELAN files are parsed; PDFs or Word documents in the same
        // bundle are neither read nor reported as inaccessible annotations.
        if (!$file instanceof File || !self::isEafFile($file)) {
          continue;
        }
        $media_access = $media->access('view', NULL, TRUE);
        $cache_metadata->addCacheableDependency($media_access);
        if (!$media_access->isAllowed()) {
          $has_forbidden = true;
          continue;
        }
        $cache_metadata->addCacheableDependency($file);
        $file_access = $file->access('download', NULL, TRUE);
        $cache_metadata->addCacheableDependency($file_access);
        if (!$file_access->isAllowed()) {
          $has_forbidden = true;
          continue;
        }
        $uri = $file->getFileUri();
        if (!$uri) {
          continue;
        }
        return $this->readEafFile($file, $uri);
      }
      return ['status' => $has_forbidden ? 'forbidden' : 'unavailable', 'content' => NULL];
    }
    return ['status' => 'unavailable', 'content' => NULL];
  }
}
