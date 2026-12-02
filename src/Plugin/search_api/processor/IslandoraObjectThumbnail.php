<?php

namespace Drupal\islandora_object_thumbnail\Plugin\search_api\processor;

use Drupal\Core\Session\AnonymousUserSession;
use Drupal\search_api\Datasource\DatasourceInterface;
use Drupal\search_api\Item\ItemInterface;
use Drupal\search_api\Processor\ProcessorPluginBase;
use Drupal\search_api\Processor\ProcessorProperty;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\media\Entity\Media;
use Drupal\node\NodeInterface;
use Drupal\views\Views;

/**
 * Adds the item's view count to the indexed data.
 *
 * @SearchApiProcessor(
 *   id = "islandora_object_thumbnail",
 *   label = @Translation("Islandora Object Thumbnail"),
 *   description = @Translation("Add index for the thumbnail of Islandora Ojbect."),
 *   stages = {
 *     "add_properties" = 0,
 *   },
 *   locked = true,
 *   hidden = false,
 * )
 */
class IslandoraObjectThumbnail extends ProcessorPluginBase {

  /**
   * The account switcher.
   *
   * @var \Drupal\Core\Session\AccountSwitcherInterface
   */
  protected $accountSwitcher;

  /**
   * The file URL generator service.
   *
   * @var \Drupal\Core\File\FileUrlGenerator
   */
  protected $fileUrlGenerator;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    /** @var static $processor */
    $processor = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $processor->accountSwitcher = $container->get('account_switcher');
    $processor->fileUrlGenerator = $container->get('file_url_generator');
    $processor->entityTypeManager = $container->get('entity_type.manager');
    return $processor;
  }

  /**
   * {@inheritdoc}
   */
  public function getPropertyDefinitions(?DatasourceInterface $datasource = NULL) {
    $properties = [];

    if (!$datasource) {
      $definition = [
        'label' => $this->t('Islandora Object Thumbnail'),
        'description' => $this->t('Thumbnail of Islandora Object to be indexed to Solr'),
        'type' => 'string',
        'processor_id' => $this->getPluginId(),
      ];
      $properties['search_api_islandora_object_thumbnail'] = new ProcessorProperty($definition);
    }

    return $properties;
  }

  /**
   * Checks if the URL loads successfully.
   *
   * @param string $url
   *   The URL to check.
   *
   * @return bool
   *   TRUE if the URL loads successfully without any redirection or error,
   *   FALSE otherwise.
   */
  public function is404($url) {
    $handle = curl_init($url);
    curl_setopt($handle, CURLOPT_RETURNTRANSFER, TRUE);

    /* Get the HTML or whatever is linked in $url. */
    curl_exec($handle);

    /* Check for 404 (file not found). */
    $httpCode = curl_getinfo($handle, CURLINFO_HTTP_CODE);

    // PHP V8 onwards do not use the curl_close as it has no effect.
    // If older version, then use curl_close.
    // Official Docs: https://www.php.net/manual/en/function.curl-close.php.
    // PHP Watch:
    // https://php.watch/versions/8.5/curl_close-curl_share_close-deprecated.
    if (PHP_VERSION_ID >= 80000) {
      unset($handle);
    }
    else {
      // phpcs:ignore -- Function curl_close() has been deprecated.
      curl_close($handle);
    }

    /* If the document did not load successfully */
    return $httpCode < 200 || $httpCode >= 300;
  }

  /**
   * Returns the rows of the thumbnail REST view for a repository item.
   *
   * @param int $nid
   *   The node ID.
   *
   * @return object[]
   *   The rows, as the view's JSON output decodes; none when the view is
   *   missing or the current user may not use it.
   */
  protected function getThumbnailRows(int $nid): array {
    $view = Views::getView('islandora_object_thumbnail');
    if (!$view || !$view->access('rest_export_1')) {
      return [];
    }
    $output = $view->executeDisplay('rest_export_1', [$nid]);
    return json_decode((string) ($output['#markup'] ?? '')) ?: [];
  }

  /**
   * {@inheritdoc}
   */
  public function addFieldValues(ItemInterface $item) {
    $datasourceId = $item->getDatasourceId();
    if ($datasourceId == 'entity:node') {
      try {
        global $base_url;
        // Process to get the thumbnail.
        $node = $item->getOriginalObject()->getValue();

        // Run the islandora_object/{node}/thumbnail REST view here instead of
        // requesting it over HTTP: a site in maintenance mode answers that
        // request with 503, so reindexing then dropped every thumbnail. Run
        // it as an anonymous user, as the HTTP request without a session
        // did, so only what visitors can see is indexed, whoever indexes.
        $this->accountSwitcher->switchTo(new AnonymousUserSession());
        try {
          $thumbnails = $this->getThumbnailRows((int) $node->id());
        }
        finally {
          $this->accountSwitcher->switchBack();
        }

        // Loop but assume each media only has ONLY ONE thumbnail.
        foreach ($thumbnails as $thumbnail) {
          // No URL when the thumbnail's file is gone.
          if (empty($thumbnail->thumbnail__target_id)) {
            continue;
          }
          $thumbnail_url = $base_url . $thumbnail->thumbnail__target_id;

          // Set value to index to Solr.
          $fields = $this->getFieldsHelper()->filterForPropertyPath($item->getFields(), NULL,
            'search_api_islandora_object_thumbnail');
          foreach ($fields as $field) {
            $field->addValue($thumbnail_url);
          }
        }
      }
      catch (\Exception $e) {
        error_log(print_r($e->getMessage(), TRUE), 0);
      }
    }
  }

  /**
   * Unused.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node.
   * @param \Drupal\search_api\Item\ItemInterface $item
   *   The search item.
   *
   * @throws \Drupal\Component\Plugin\Exception\InvalidPluginDefinitionException
   * @throws \Drupal\Component\Plugin\Exception\PluginNotFoundException
   */
  public function getThumbnailByField(NodeInterface $node, ItemInterface $item) {
    // Check the node is islandora_object with media field.
    if ($node->hasField('field_islandora_object_media')) {

      // Get the referenced media.
      $referred_medias = $node->get('field_islandora_object_media');
      // Loop through each media.
      foreach ($referred_medias as $refferred_media) {
        $iterator = Media::load($refferred_media->getValue()['target_id']);

        $has_thumbnail = FALSE;
        // Check if this media has thumbnail assigned by Media Use.
        if ((get_class($iterator) === "Drupal\media\Entity\Media") &&
          $iterator->hasField("field_media_use")) {
          $media_uses = $iterator->get("field_media_use")->referencedEntities();
          // Loop through media uses to check if there is Thumbnail.
          foreach ($media_uses as $media_use) {
            if ($media_use->label() === "Thumbnail Image") {
              $has_thumbnail = TRUE;

              // Break since we assume that one media has ONLY one thumbnail.
              break;
            }
          }
        }

        // Get the thumbnail if there is thumbnail assigned based on the
        // Media Use.
        if ($has_thumbnail) {
          $file_uri = NULL;
          $generic_thumbnail = $this->fileUrlGenerator->generateAbsoluteString("public://media-icons/generic/generic.png");
          if ($iterator->hasField('field_media_image')) {
            /** @var \Drupal\file\FileInterface $file */
            $file = $iterator->field_media_image->entity;
            $file_uri = $file->getFileUri();
            $generic_thumbnail = $this->fileUrlGenerator->generateAbsoluteString("public://media-icons/generic/image.png");
          }
          elseif ($iterator->hasField('field_media_audio_file')) {
            /** @var \Drupal\file\FileInterface $file */
            $file = $iterator->field_media_audio_file->entity;
            $file_uri = $file->getFileUri();
            $generic_thumbnail = $this->fileUrlGenerator->generateAbsoluteString("public://media-icons/generic/audio.png");
          }
          elseif ($iterator->hasField('field_media_video_file')) {
            /** @var \Drupal\file\FileInterface $file */
            $file = $iterator->field_media_video_file->entity;
            $file_uri = $file->getFileUri();
            $generic_thumbnail = $this->fileUrlGenerator->generateAbsoluteString("public://media-icons/generic/video.png");
          }
          elseif ($iterator->hasField('field_media_file')) {
            /** @var \Drupal\file\FileInterface $file */
            $file = $iterator->field_media_file->entity;
            $file_uri = $file->getFileUri();
            $generic_thumbnail = $this->fileUrlGenerator->generateAbsoluteString("public://media-icons/generic/generic.png");
          }
          elseif ($iterator->hasField('field_media_document')) {
            /** @var \Drupal\file\FileInterface $file */
            $file = $iterator->field_media_document->entity;
            $file_uri = $file->getFileUri();
            $generic_thumbnail = $this->fileUrlGenerator->generateAbsoluteString("public://media-icons/generic/audio.png");
          }

          $fields = $this->getFieldsHelper()->filterForPropertyPath($item->getFields(), NULL,
            'search_api_islandora_object_thumbnail');
          if (isset($file_uri)) {
            $style = $this->entityTypeManager->getStorage('image_style')->load('large');
            $file_url = $style->buildUrl($file_uri . ".jpg");
            foreach ($fields as $field) {
              if ($this->is404($file_url)) {
                $field->addValue($generic_thumbnail);
              }
              else {
                $field->addValue($file_url);
              }
            }
          }
          // Break since we assume that one media has ONLY one thumbnail.
          break;
        }
      }
    }
  }

}
