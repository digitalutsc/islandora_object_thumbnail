<?php

namespace Drupal\Tests\islandora_object_thumbnail\Functional;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\media\Entity\Media;
use Drupal\media\MediaInterface;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Entity\Server;
use Drupal\search_api\Item\Field;
use Drupal\search_api\Utility\Utility;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\Tests\TestFileCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\views\Entity\View;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the "Islandora Object Thumbnail" processor.
 *
 * The processor runs the site's islandora_object/{node}/thumbnail REST view
 * (installed from the module's optional config) for the thumbnail of a
 * repository item: the "large" image style URL of the thumbnail of its
 * media whose media use is "Thumbnail Image".
 *
 * @group islandora_object_thumbnail
 */
#[RunTestsInSeparateProcesses]
class IslandoraObjectThumbnailTest extends BrowserTestBase {

  use MediaTypeCreationTrait;
  use TestFileCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected $profile = 'minimal';

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'file',
    'image',
    'media',
    'node',
    'rest',
    'serialization',
    'taxonomy',
    'views',
    'search_api_db',
    'islandora_object_thumbnail',
  ];

  /**
   * The search index.
   *
   * @var \Drupal\search_api\IndexInterface
   */
  protected $index;

  /**
   * The media use terms, keyed by name.
   *
   * @var \Drupal\taxonomy\TermInterface[]
   */
  protected $mediaUses = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // The fields of an Islandora Lite site.
    Vocabulary::create([
      'vid' => 'islandora_media_use',
      'name' => 'Islandora Media Use',
    ])->save();
    foreach (['Thumbnail Image', 'Original File', 'Service File'] as $name) {
      $this->mediaUses[$name] = Term::create([
        'vid' => 'islandora_media_use',
        'name' => $name,
      ]);
      $this->mediaUses[$name]->save();
    }

    $this->createMediaType('image', ['id' => 'image', 'label' => 'Image']);
    $this->addReferenceField('media', 'image', 'field_media_use', 'taxonomy_term');

    NodeType::create([
      'type' => 'islandora_object',
      'name' => 'Repository Item',
    ])->save();
    $this->addReferenceField('node', 'islandora_object', 'field_islandora_object_media', 'media');

    // The optional view needs those fields.
    $this->container->get('config.installer')->installOptionalConfig();
    $this->assertNotNull(View::load('islandora_object_thumbnail'));
    $this->container->get('router.builder')->rebuild();

    // Anonymous users may view media, as on the sites.
    Role::load(AccountInterface::ANONYMOUS_ROLE)
      ->grantPermission('view media')
      ->save();

    Server::create([
      'id' => 'server',
      'name' => 'Server',
      'status' => TRUE,
      'backend' => 'search_api_db',
      'backend_config' => ['database' => 'default:default'],
    ])->save();
    $this->index = Index::create([
      'id' => 'index',
      'name' => 'Index',
      'status' => TRUE,
      'datasource_settings' => [
        'entity:node' => [],
        'entity:media' => [],
      ],
      'server' => 'server',
      'tracker_settings' => ['default' => []],
      'options' => ['index_directly' => FALSE],
    ]);
    $field = new Field($this->index, 'islandora_object_thumbnail');
    $field->setType('string');
    $field->setPropertyPath('search_api_islandora_object_thumbnail');
    $field->setLabel('Islandora Object Thumbnail');
    $this->index->addField($field);
    $this->index->save();
  }

  /**
   * The processor is locked on every index and adds one general property.
   */
  public function testProperty(): void {
    $this->assertTrue($this->index->isValidProcessor('islandora_object_thumbnail'));
    $processor = $this->index->getProcessor('islandora_object_thumbnail');
    $this->assertTrue($processor->isLocked());
    $this->assertFalse($processor->isHidden());

    $properties = $processor->getPropertyDefinitions();
    $this->assertSame(['search_api_islandora_object_thumbnail'], array_keys($properties));
    $this->assertSame('string', $properties['search_api_islandora_object_thumbnail']->getDataType());
    $datasource = $this->index->getDatasource('entity:node');
    $this->assertSame([], $processor->getPropertyDefinitions($datasource));
  }

  /**
   * The REST view lists the thumbnail of a repository item.
   */
  public function testThumbnailView(): void {
    $media = $this->createImageMedia(['Thumbnail Image']);
    $node = $this->createObject([$media]);

    $this->drupalGet('islandora_object/' . $node->id() . '/thumbnail');
    $this->assertSession()->statusCodeEquals(200);
    $rows = json_decode($this->getSession()->getPage()->getContent());
    $this->assertCount(1, $rows);
    $this->assertStringContainsString('/styles/large/public/', $rows[0]->thumbnail__target_id);
  }

  /**
   * A repository item gets the URL of its thumbnail in the large style.
   */
  public function testThumbnail(): void {
    $media = $this->createImageMedia(['Thumbnail Image'], 'thumb.png');
    $node = $this->createObject([$media]);

    $values = $this->thumbnailValues($node);
    $this->assertCount(1, $values);
    $this->assertThumbnailUrl($values[0], 'thumb.png');
  }

  /**
   * A media item with several uses, one of them Thumbnail Image, counts.
   */
  public function testThumbnailAmongOtherUses(): void {
    $media = $this->createImageMedia(['Original File', 'Thumbnail Image'], 'both.png');
    $node = $this->createObject([$media]);

    $values = $this->thumbnailValues($node);
    $this->assertCount(1, $values);
    $this->assertThumbnailUrl($values[0], 'both.png');
  }

  /**
   * Items without media or without a thumbnail get no value.
   */
  public function testNoThumbnail(): void {
    $this->assertNoThumbnail($this->createObject());

    $original = $this->createImageMedia(['Original File']);
    $service = $this->createImageMedia(['Service File']);
    $no_use = $this->createImageMedia([]);
    $node = $this->createObject([$original, $service, $no_use]);
    $this->assertNoThumbnail($node);
  }

  /**
   * The thumbnail media is found among the item's other media.
   */
  public function testMultipleMedia(): void {
    $original = $this->createImageMedia(['Original File'], 'original.png');
    $thumbnail = $this->createImageMedia(['Thumbnail Image'], 'thumbnail.png');
    $node = $this->createObject([$original, $thumbnail]);

    $values = $this->thumbnailValues($node);
    $this->assertCount(1, $values);
    $this->assertThumbnailUrl($values[0], 'thumbnail.png');
  }

  /**
   * An item with two thumbnail media gets one thumbnail.
   */
  public function testTwoThumbnails(): void {
    $first = $this->createImageMedia(['Thumbnail Image'], 'first.png');
    $second = $this->createImageMedia(['Thumbnail Image'], 'second.png');
    $node = $this->createObject([$first, $second]);

    $values = $this->thumbnailValues($node);
    $this->assertCount(1, $values);
    $this->assertMatchesRegularExpression('@/(first|second)\.png(\.[a-z]+)?\?itok=@', $values[0]);
  }

  /**
   * A thumbnail whose file is gone gives no value.
   */
  public function testMissingFile(): void {
    $media = $this->createImageMedia(['Thumbnail Image']);
    $node = $this->createObject([$media]);
    $media->get('thumbnail')->entity->delete();

    $this->assertNoThumbnail($node);
  }

  /**
   * An unpublished thumbnail media item still gives its thumbnail.
   *
   * The REST view doesn't filter on the media item's status. A public image
   * can be loaded by anyone; the derivative of a private image of an
   * unpublished media item is denied to anonymous users.
   */
  public function testUnpublishedMedia(): void {
    $media = $this->createImageMedia(['Thumbnail Image'], 'unpublished.png');
    $media->setUnpublished()->save();
    $node = $this->createObject([$media]);
    $values = $this->thumbnailValues($node);
    $this->assertCount(1, $values);
    $this->assertThumbnailUrl($values[0], 'unpublished.png');

    $private = $this->createImageMedia(['Thumbnail Image'], 'private.png', 'private');
    $private->setUnpublished()->save();
    $node = $this->createObject([$private]);
    $values = $this->thumbnailValues($node);
    $this->assertCount(1, $values);
    $this->assertStringContainsString('/system/files/styles/large/private/private.png', $values[0]);
    $this->drupalGet($values[0]);
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * Only repository items (nodes) get a thumbnail.
   */
  public function testMediaItem(): void {
    $media = $this->createImageMedia(['Thumbnail Image']);
    $this->createObject([$media]);
    $this->assertNoThumbnail($media);
  }

  /**
   * Without the REST view, indexing goes on without a thumbnail.
   */
  public function testWithoutView(): void {
    $node = $this->createObject([$this->createImageMedia(['Thumbnail Image'])]);
    View::load('islandora_object_thumbnail')->delete();
    $this->container->get('router.builder')->rebuild();

    $this->assertNoThumbnail($node);
  }

  /**
   * A site in maintenance mode still indexes thumbnails.
   *
   * Reindexing during maintenance used to drop every thumbnail, because the
   * site answers requests for the REST view with 503 then.
   */
  public function testMaintenanceMode(): void {
    $node = $this->createObject([
      $this->createImageMedia(['Thumbnail Image'], 'maintenance.png'),
    ]);
    $state = $this->container->get('state');
    $state->set('system.maintenance_mode', TRUE);
    $values = $this->thumbnailValues($node);
    $state->set('system.maintenance_mode', FALSE);

    $this->assertCount(1, $values);
    $this->assertThumbnailUrl($values[0], 'maintenance.png');
  }

  /**
   * The view runs for an anonymous user, whoever does the indexing.
   *
   * Indexed thumbnails are shown in public search results, so an admin who
   * saves an item or indexes from the UI must not index what visitors can't
   * see: without "access content", anonymous users can't use the view.
   */
  public function testIndexedAsAnonymous(): void {
    $node = $this->createObject([$this->createImageMedia(['Thumbnail Image'])]);
    Role::load(AccountInterface::ANONYMOUS_ROLE)
      ->revokePermission('access content')
      ->save();
    $admin = $this->drupalCreateUser([], NULL, TRUE);
    $this->container->get('current_user')->setAccount($admin);

    $this->assertNoThumbnail($node);
    $this->assertSame((int) $admin->id(), (int) $this->container->get('current_user')->id());
  }

  /**
   * The thumbnail URL reaches the search server.
   */
  public function testIndexing(): void {
    $node = $this->createObject([
      $this->createImageMedia(['Thumbnail Image'], 'indexed.png'),
    ]);
    $this->createObject();

    $this->index->reindex();
    // Two nodes and one media item.
    $this->assertSame(3, $this->index->indexItems());

    $value = $this->thumbnailValues($node)[0];
    $results = $this->index->query()
      ->addCondition('islandora_object_thumbnail', $value)
      ->execute();
    $this->assertSame([
      Utility::createCombinedId('entity:node', $node->id() . ':en'),
    ], array_keys($results->getResultItems()));
  }

  /**
   * Adds an entity reference field, creating its storage if needed.
   *
   * @param string $entity_type_id
   *   The entity type of the field.
   * @param string $bundle
   *   The bundle.
   * @param string $field_name
   *   The field name.
   * @param string $target_type
   *   The entity type it references.
   */
  protected function addReferenceField(string $entity_type_id, string $bundle, string $field_name, string $target_type): void {
    FieldStorageConfig::create([
      'field_name' => $field_name,
      'entity_type' => $entity_type_id,
      'type' => 'entity_reference',
      'cardinality' => -1,
      'settings' => ['target_type' => $target_type],
    ])->save();
    FieldConfig::create([
      'field_name' => $field_name,
      'entity_type' => $entity_type_id,
      'bundle' => $bundle,
      'label' => $field_name,
    ])->save();
  }

  /**
   * Creates an image media item.
   *
   * @param string[] $uses
   *   The names of its media use terms.
   * @param string $filename
   *   (optional) The name of its file.
   * @param string $scheme
   *   (optional) The file's scheme.
   *
   * @return \Drupal\media\MediaInterface
   *   The saved media item.
   */
  protected function createImageMedia(array $uses, string $filename = '', string $scheme = 'public'): MediaInterface {
    $filename = $filename ?: $this->randomMachineName() . '.png';
    $image = current($this->getTestFiles('image'));
    $uri = "$scheme://$filename";
    $this->container->get('file_system')->copy($image->uri, $uri);
    $file = File::create(['uri' => $uri, 'filename' => $filename]);
    $file->setPermanent();
    $file->save();

    $media_uses = [];
    foreach ($uses as $use) {
      $media_uses[] = ['target_id' => $this->mediaUses[$use]->id()];
    }
    $media = Media::create([
      'bundle' => 'image',
      'name' => $filename,
      'field_media_image' => ['target_id' => $file->id(), 'alt' => 'Alt'],
      'field_media_use' => $media_uses,
    ]);
    $media->save();
    return $media;
  }

  /**
   * Creates a repository item.
   *
   * @param \Drupal\media\MediaInterface[] $media
   *   Its media.
   *
   * @return \Drupal\node\NodeInterface
   *   The saved node.
   */
  protected function createObject(array $media = []): NodeInterface {
    $node = Node::create([
      'type' => 'islandora_object',
      'title' => $this->randomMachineName(),
      'field_islandora_object_media' => $media,
    ]);
    $node->save();
    return $node;
  }

  /**
   * Returns the thumbnail values an entity gets when it is indexed.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The node or media item.
   *
   * @return array
   *   The values of the islandora_object_thumbnail field.
   */
  protected function thumbnailValues(ContentEntityInterface $entity): array {
    $datasource_id = 'entity:' . $entity->getEntityTypeId();
    $item_id = Utility::createCombinedId($datasource_id, $entity->id() . ':en');
    $item = $this->container->get('search_api.fields_helper')
      ->createItemFromObject($this->index, $entity->getTypedData(), $item_id);
    return $item->getField('islandora_object_thumbnail')->getValues();
  }

  /**
   * Asserts an entity gets no thumbnail value.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The node or media item.
   */
  protected function assertNoThumbnail(ContentEntityInterface $entity): void {
    $values = $this->thumbnailValues($entity);
    $this->assertSame([], $values, 'Indexed: ' . implode(', ', $values));
  }

  /**
   * Asserts a value is a working large-style URL of an image.
   *
   * @param string $url
   *   The indexed value.
   * @param string $filename
   *   The name of the image file.
   */
  protected function assertThumbnailUrl(string $url, string $filename): void {
    global $base_url;
    $this->assertStringStartsWith("$base_url/", $url);
    // Drupal 11's large style also converts the image (to AVIF).
    $this->assertMatchesRegularExpression('@/styles/large/public/' . preg_quote($filename, '@') . '(\.[a-z]+)?\?itok=@', $url);
    // The derivative is generated and served.
    $this->drupalGet($url);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseHeaderContains('Content-Type', 'image/');
  }

}
