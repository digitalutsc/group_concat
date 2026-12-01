<?php

namespace Drupal\Tests\group_concat\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\group_concat\Plugin\views\query\ConcatSql;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\group_concat\Traits\GroupConcatTestTrait;
use Drupal\views\Plugin\views\query\Sql;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Group Concat aggregation methods on real node views.
 *
 * @group group_concat
 */
#[RunTestsInSeparateProcesses]
class GroupConcatAggregationTest extends KernelTestBase {

  use GroupConcatTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'field',
    'text',
    'filter',
    'views',
    'group_concat',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'node', 'filter', 'views']);
    foreach (['page', 'article'] as $type) {
      NodeType::create(['type' => $type, 'name' => ucfirst($type)])->save();
    }
  }

  /**
   * Creates nodes of a type with the given titles.
   *
   * @param string $type
   *   The content type.
   * @param string[] $titles
   *   The node titles.
   */
  protected function createNodes(string $type, array $titles): void {
    foreach ($titles as $title) {
      Node::create(['type' => $type, 'title' => $title])->save();
    }
  }

  /**
   * Creates the standard data set: three pages and one article.
   */
  protected function createStandardNodes(): void {
    $this->createNodes('page', ['Alpha', 'Beta', 'Gamma']);
    $this->createNodes('article', ['Delta']);
  }

  /**
   * Executes a view and returns the raw value of a field per row.
   *
   * @param string $view_id
   *   The view ID.
   * @param string $key_field
   *   The node_field_data field whose raw value keys the result.
   * @param string $value_field
   *   The field whose raw value is returned.
   * @param array $args
   *   The contextual filter arguments.
   *
   * @return array
   *   Raw values keyed by the raw key field value, in result order.
   */
  protected function runView(string $view_id, string $key_field = 'type', string $value_field = 'title', array $args = []): array {
    $view = Views::getView($view_id);
    $view->setDisplay('default');
    $view->setArguments($args);
    $view->execute();
    $values = [];
    foreach ($view->result as $row) {
      $key = $row->{'node_field_data_' . $key_field};
      $values[$key] = $view->field[$value_field]->getValue($row);
    }
    $view->destroy();
    return $values;
  }

  /**
   * Splits a concatenated value into its sorted parts.
   *
   * @param string|null $value
   *   The concatenated value.
   *
   * @return string[]
   *   The parts, sorted.
   */
  protected function parts(?string $value): array {
    $parts = explode(',', (string) $value);
    sort($parts);
    return $parts;
  }

  /**
   * Tests that node views use the module's query plugin.
   */
  public function testQueryPlugin(): void {
    $this->createGroupConcatView('gc_test');
    $view = Views::getView('gc_test');
    $view->setDisplay('default');
    $view->initQuery();
    $this->assertInstanceOf(ConcatSql::class, $view->query);

    $info = $view->query->getAggregationInfo();
    // The core methods are still there.
    foreach (['group', 'count', 'sum', 'min', 'max'] as $method) {
      $this->assertArrayHasKey($method, $info);
    }
    $this->assertSame('Group Concat', (string) $info['group_concat']['title']);
    $this->assertSame('aggregationMethodSimple', $info['group_concat']['method']);
    $this->assertSame('Group Concat DISTINCT', (string) $info['group_concat_distinct']['title']);
    $this->assertSame('aggregationMethodDistinct', $info['group_concat_distinct']['method']);
    foreach (['group_concat', 'group_concat_distinct'] as $method) {
      $this->assertSame([
        'argument' => 'groupby_numeric',
        'field' => 'standard',
        'filter' => 'groupby_string',
        'sort' => 'groupby_numeric',
      ], $info[$method]['handler']);
    }
    $this->assertSame('GROUP_CONCAT(node_field_data.title)', $view->query->aggregationMethodSimple('group_concat', 'node_field_data.title'));
    $this->assertSame('GROUP_CONCAT(DISTINCT node_field_data.title)', $view->query->aggregationMethodDistinct('group_concat_distinct', 'node_field_data.title'));

    // Only node views get the query plugin; other base tables keep core's.
    $data = $this->container->get('views.views_data');
    $this->assertSame('concat_query', $data->get('node_field_data')['table']['base']['query_id']);
    $this->assertSame('views_query', $data->get('users_field_data')['table']['base']['query_id'] ?? 'views_query');
    $this->assertNotInstanceOf(ConcatSql::class, $this->container->get('plugin.manager.views.query')->createInstance('views_query'));
    $this->assertInstanceOf(Sql::class, $view->query);
  }

  /**
   * Tests concatenating several values and a single value per group.
   */
  public function testGroupConcat(): void {
    $this->createStandardNodes();
    $this->createGroupConcatView('gc_test');

    $values = $this->runView('gc_test');
    $this->assertSame(['article', 'page'], array_keys($values));
    $this->assertSame('Delta', $values['article']);
    // GROUP_CONCAT joins with a comma and no space, on SQLite and MySQL.
    $this->assertSame(['Alpha', 'Beta', 'Gamma'], $this->parts($values['page']));
    $this->assertSame(strlen('Alpha,Beta,Gamma'), strlen($values['page']));

    // The rendered field is the plain concatenated value.
    $view = Views::getView('gc_test');
    $view->setDisplay('default');
    $view->execute();
    $this->assertSame('Delta', (string) $view->style_plugin->getField(0, 'title'));
    $this->assertSame($values['page'], (string) $view->style_plugin->getField(1, 'title'));
  }

  /**
   * Tests Group Concat DISTINCT against Group Concat with duplicates.
   */
  public function testDistinct(): void {
    $this->createNodes('page', ['Same', 'Same', 'Other']);
    $this->createGroupConcatView('gc_all');
    $this->createGroupConcatView('gc_distinct', 'group_concat_distinct');

    $this->assertSame(['Other', 'Same', 'Same'], $this->parts($this->runView('gc_all')['page']));
    $this->assertSame(['Other', 'Same'], $this->parts($this->runView('gc_distinct')['page']));
  }

  /**
   * Tests the concatenated output is escaped when rendered.
   */
  public function testEscaping(): void {
    $this->createNodes('page', ['<script>alert("x")</script>', 'Tom & Jerry']);
    $this->createGroupConcatView('gc_test');

    $view = Views::getView('gc_test');
    $view->setDisplay('default');
    $output = $view->preview();
    $html = (string) $this->container->get('renderer')->renderInIsolation($output);
    $this->assertStringNotContainsString('<script>', $html);
    $this->assertStringContainsString('&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;', $html);
    $this->assertStringContainsString('Tom &amp; Jerry', $html);
  }

  /**
   * Tests a multiple-value field concatenated per node, and nodes without it.
   */
  public function testMultipleValueFieldAndNull(): void {
    $this->createNoteNodes();
    $this->createNoteView('gc_field');

    $values = $this->runView('gc_field', 'title', 'field_note');
    ksort($values);
    $this->assertSame(['Bare', 'Single', 'Tagged'], array_keys($values));
    $this->assertSame(['one', 'three', 'two'], $this->parts($values['Tagged']));
    $this->assertSame('solo', $values['Single']);
    // A node without values gives NULL, rendered as an empty string.
    $this->assertNull($values['Bare']);
    $view = Views::getView('gc_field');
    $view->setDisplay('default');
    $view->execute();
    foreach ($view->result as $index => $row) {
      if ((string) $view->style_plugin->getField($index, 'title') === 'Bare') {
        $this->assertSame('', (string) $view->style_plugin->getField($index, 'field_note'));
      }
    }
  }

  /**
   * Creates pages with zero, one and three values in a multiple-value field.
   */
  protected function createNoteNodes(): void {
    FieldStorageConfig::create([
      'field_name' => 'field_note',
      'entity_type' => 'node',
      'type' => 'string',
      'cardinality' => -1,
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_note',
      'entity_type' => 'node',
      'bundle' => 'page',
    ])->save();
    Node::create([
      'type' => 'page',
      'title' => 'Tagged',
      'field_note' => ['one', 'two', 'three'],
    ])->save();
    Node::create([
      'type' => 'page',
      'title' => 'Single',
      'field_note' => ['solo'],
    ])->save();
    Node::create(['type' => 'page', 'title' => 'Bare'])->save();
  }

  /**
   * Creates a view grouped by title that concatenates field_note.
   *
   * @param string $id
   *   The view ID.
   * @param array $filters
   *   The view filters.
   */
  protected function createNoteView(string $id, array $filters = []): void {
    $this->createGroupConcatView($id, 'group_concat', [
      'fields' => [
        'title' => $this->viewsField('title', 'group'),
        'field_note' => [
          'id' => 'field_note',
          'table' => 'node__field_note',
          'field' => 'field_note',
          'entity_type' => 'node',
          'entity_field' => 'field_note',
          'group_type' => 'group_concat',
          'group_column' => 'value',
          'plugin_id' => 'field',
        ],
      ],
      'sorts' => [],
      'filters' => $filters,
    ]);
  }

  /**
   * Tests the empty and not empty operators on a concatenated field.
   */
  public function testEmptyFilter(): void {
    $this->createNoteNodes();
    foreach (['empty' => ['Bare'], 'not empty' => ['Single', 'Tagged']] as $operator => $expected) {
      $id = 'gc_' . str_replace(' ', '_', $operator);
      $this->createNoteView($id, [
        'field_note_value' => [
          'id' => 'field_note_value',
          'table' => 'node__field_note',
          'field' => 'field_note_value',
          'entity_type' => 'node',
          'entity_field' => 'field_note',
          'group_type' => 'group_concat',
          'operator' => $operator,
          'value' => '',
          'plugin_id' => 'string',
        ],
      ]);
      $titles = array_keys($this->runView($id, 'title', 'field_note'));
      sort($titles);
      $this->assertSame($expected, $titles, $operator);
    }
  }

  /**
   * Tests sorting the rows by the concatenated value.
   */
  public function testSort(): void {
    $this->createNodes('page', ['Zulu']);
    $this->createNodes('article', ['Alpha', 'Alpha']);
    foreach (['ASC' => ['article', 'page'], 'DESC' => ['page', 'article']] as $order => $expected) {
      $id = 'gc_sort_' . strtolower($order);
      $this->createGroupConcatView($id, 'group_concat', [
        'sorts' => [
          'title' => [
            'id' => 'title',
            'table' => 'node_field_data',
            'field' => 'title',
            'group_type' => 'group_concat',
            'order' => $order,
            'plugin_id' => 'standard',
          ],
        ],
      ]);
      $this->assertSame($expected, array_keys($this->runView($id)), $order);
    }
  }

  /**
   * Tests a contextual filter on the concatenated value.
   */
  public function testArgument(): void {
    $this->createStandardNodes();
    $this->createGroupConcatView('gc_arg', 'group_concat', [
      'arguments' => [
        'title' => [
          'id' => 'title',
          'table' => 'node_field_data',
          'field' => 'title',
          'group_type' => 'group_concat',
          'plugin_id' => 'string',
          'default_action' => 'ignore',
        ],
      ],
    ]);
    $this->assertSame(['article'], array_keys($this->runView('gc_arg', 'type', 'title', ['Delta'])));
    $this->assertSame([], $this->runView('gc_arg', 'type', 'title', ['Alpha']));
    $this->assertSame(['article', 'page'], array_keys($this->runView('gc_arg')));
  }

  /**
   * Tests every string filter operator on the concatenated value.
   *
   * The pages concatenate to "Alpha,Beta,Gamma" (in any order), the article
   * to "Delta".
   *
   * @param string $operator
   *   The filter operator.
   * @param string $value
   *   The filter value.
   * @param string[] $expected
   *   The content types expected in the result.
   * @param string $group_type
   *   The aggregation type of the filter.
   *
   * @dataProvider providerFilter
   */
  #[DataProvider('providerFilter')]
  public function testFilter(string $operator, string $value, array $expected, string $group_type = 'group_concat'): void {
    $this->createStandardNodes();
    $this->createNodes('article', ["O'Brien"]);
    $this->createNodes('page', ['Delta']);
    $this->createGroupConcatView('gc_filter', $group_type, [
      'filters' => ['title' => $this->titleFilter($operator, $value, $group_type)],
    ]);
    $actual = array_keys($this->runView('gc_filter'));
    $this->assertSame($expected, $actual, "Operator $operator, value $value, result " . json_encode($actual));
  }

  /**
   * Data provider for testFilter().
   *
   * The pages are Alpha, Beta, Gamma and Delta; the articles Delta and
   * O'Brien.
   *
   * @return array
   *   Test cases.
   */
  public static function providerFilter(): array {
    return [
      'equals' => ['=', "Delta,O'Brien", ['article']],
      'not equals' => ['!=', "Delta,O'Brien", ['page']],
      'contains' => ['contains', 'Beta', ['page']],
      'contains quote' => ['contains', "O'B", ['article']],
      'any word' => ['word', 'Beta Zzz', ['page']],
      'any word, both' => ['word', 'Delta Zzz', ['article', 'page']],
      'any word, none' => ['word', 'Zzz Yyy', []],
      'any word with a quote' => ['word', "O'Brien Zzz", ['article']],
      'all words' => ['allwords', 'Alpha Gamma', ['page']],
      'all words, one missing' => ['allwords', 'Alpha Zzz', []],
      'all words with a quote' => ['allwords', "O'Brien Delta", ['article']],
      'all words, phrase' => ['allwords', '"Alpha"', ['page']],
      'starts' => ['starts', "O'B", []],
      'not starts' => ['not_starts', 'Zzz', ['article', 'page']],
      'ends' => ['ends', 'rien', ['article']],
      'not ends' => ['not_ends', 'rien', ['page']],
      'not contains' => ['not', 'Beta', ['article']],
      'shorter than' => ['shorterthan', '20', ['article']],
      'longer than' => ['longerthan', '20', ['page']],
      'regex' => ['regular_expression', 'Brien$', ['article']],
      'not regex' => ['not_regular_expression', 'Brien$', ['page']],
      'distinct contains' => ['contains', 'Gamma', ['page'], 'group_concat_distinct'],
    ];
  }

}
