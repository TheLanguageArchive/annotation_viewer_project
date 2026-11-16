<?php

namespace Drupal\flat_media_visualization\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

/** Configures private or source-adjacent visualization cache storage. */
final class VisualizationSettingsForm extends ConfigFormBase {

  private const CONFIG = 'flat_media_visualization.settings';

  public function getFormId(): string {
    return 'flat_media_visualization_settings';
  }

  protected function getEditableConfigNames(): array {
    return [self::CONFIG];
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config(self::CONFIG);
    $form['override_notice'] = [
      '#markup' => '<p>' . $this->t('Values in settings.php with the same names override these saved settings at runtime.') . '</p>',
    ];
    $form['flat_visualization_cache_location'] = [
      '#type' => 'radios',
      '#title' => $this->t('Cache location'),
      '#options' => [
        'private' => $this->t('Drupal private storage'),
        'source' => $this->t('Beside the physical source file'),
      ],
      '#default_value' => $config->get('flat_visualization_cache_location') ?: 'private',
      '#description' => $this->t('Source-adjacent files are stored in the source directory’s Streaming subdirectory and remain access-checked by Drupal.'),
    ];
    $sourceVisible = [
      'visible' => [':input[name="flat_visualization_cache_location"]' => ['value' => 'source']],
    ];
    $form['source'] = ['#type' => 'details', '#title' => $this->t('Source-adjacent cache'), '#open' => TRUE, '#states' => $sourceVisible];
    $form['source']['flat_visualization_source_cache_roots'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Allowed archive roots'),
      '#default_value' => implode("\n", $config->get('flat_visualization_source_cache_roots') ?: []),
      '#description' => $this->t('One absolute container path per line. The resolved source path must be below one of these roots.'),
      '#rows' => 3,
    ];
    $form['source']['flat_visualization_source_cache_subdirectory'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Cache subdirectory'),
      '#default_value' => $config->get('flat_visualization_source_cache_subdirectory') ?: 'Streaming',
      '#description' => $this->t('One directory name relative to the source. For example, Streaming produces my_video.mpeg.peaks.json beside the streaming copy.'),
      '#required' => TRUE,
    ];
    $form['source']['flat_visualization_source_path_endpoint'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Physical source path API endpoint'),
      '#default_value' => $config->get('flat_visualization_source_path_endpoint') ?: '',
      '#description' => $this->t('For fedora:// sources only. Use {uri} for the encoded URI or {path} for the encoded path without its scheme. Leave empty when sources have a local real path.'),
    ];
    $form['source']['flat_visualization_source_path_json_field'] = [
      '#type' => 'textfield',
      '#title' => $this->t('JSON path field'),
      '#default_value' => $config->get('flat_visualization_source_path_json_field') ?: 'path',
      '#description' => $this->t('The API may return plain text or JSON. For JSON, this is the field containing the absolute physical path.'),
    ];
    $form['source']['headers'] = [
      '#markup' => '<p>' . $this->t('Configure API authentication headers in settings.php as flat_visualization_source_path_headers so credentials are not saved in Drupal configuration.') . '</p>',
    ];
    return parent::buildForm($form, $form_state);
  }

  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if ($form_state->getValue('flat_visualization_cache_location') !== 'source') return;
    $roots = preg_split('/\R/', (string) $form_state->getValue('flat_visualization_source_cache_roots')) ?: [];
    $roots = array_values(array_filter(array_map('trim', $roots)));
    if (!$roots) $form_state->setErrorByName('flat_visualization_source_cache_roots', $this->t('Provide at least one allowed archive root.'));
    foreach ($roots as $root) {
      if (!str_starts_with($root, '/')) $form_state->setErrorByName('flat_visualization_source_cache_roots', $this->t('Archive roots must be absolute container paths.'));
    }
    $subdirectory = trim((string) $form_state->getValue('flat_visualization_source_cache_subdirectory'));
    if ($subdirectory === '' || str_contains($subdirectory, '..') || str_contains($subdirectory, '/') || str_contains($subdirectory, '\\')) {
      $form_state->setErrorByName('flat_visualization_source_cache_subdirectory', $this->t('The cache subdirectory must be one directory name.'));
    }
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $roots = preg_split('/\R/', (string) $form_state->getValue('flat_visualization_source_cache_roots')) ?: [];
    $roots = array_values(array_filter(array_map('trim', $roots)));
    $this->configFactory->getEditable(self::CONFIG)
      ->set('flat_visualization_cache_location', $form_state->getValue('flat_visualization_cache_location'))
      ->set('flat_visualization_source_cache_roots', $roots)
      ->set('flat_visualization_source_cache_subdirectory', trim((string) $form_state->getValue('flat_visualization_source_cache_subdirectory')))
      ->set('flat_visualization_source_path_endpoint', trim((string) $form_state->getValue('flat_visualization_source_path_endpoint')))
      ->set('flat_visualization_source_path_json_field', trim((string) $form_state->getValue('flat_visualization_source_path_json_field')) ?: 'path')
      ->save();
    parent::submitForm($form, $form_state);
  }

}
