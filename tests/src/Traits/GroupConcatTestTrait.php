<?php

namespace Drupal\Tests\group_concat\Traits;

use Drupal\views\Entity\View;

/**
 * Builds node views that aggregate with the Group Concat methods.
 */
trait GroupConcatTestTrait {

  /**
   * Creates a node view grouped by content type.
   *
   * The view has the content type as its grouping field and the title
   * aggregated with $group_type, sorted by content type.
   *
   * @param string $id
   *   The view ID.
   * @param string $group_type
   *   The aggregation type of the title field.
   * @param array $overrides
   *   Display options merged over the default display options, for example
   *   'filters', 'sorts', 'arguments' or 'fields'.
   * @param array $page
   *   If not empty, a page display is added with this path.
   *
   * @return \Drupal\views\Entity\View
   *   The saved view.
   */
  protected function createGroupConcatView(string $id, string $group_type = 'group_concat', array $overrides = [], string $page = ''): View {
    $display_options = $overrides + [
      'access' => ['type' => 'none'],
      'cache' => ['type' => 'none'],
      'query' => ['type' => 'views_query', 'options' => []],
      'exposed_form' => ['type' => 'basic'],
      'pager' => ['type' => 'none'],
      'style' => ['type' => 'default'],
      'row' => ['type' => 'fields'],
      'group_by' => TRUE,
      'fields' => [
        'type' => $this->viewsField('type', 'group', [
          'group_column' => 'target_id',
          // Render the machine name.
          'type' => 'entity_reference_entity_id',
        ]),
        'title' => $this->viewsField('title', $group_type),
      ],
      'sorts' => [
        'type' => [
          'id' => 'type',
          'table' => 'node_field_data',
          'field' => 'type',
          'group_type' => 'group',
          'order' => 'ASC',
          'plugin_id' => 'standard',
        ],
      ],
    ];
    $displays = [
      'default' => [
        'display_plugin' => 'default',
        'id' => 'default',
        'display_title' => 'Default',
        'position' => 0,
        'display_options' => $display_options,
      ],
    ];
    if ($page) {
      $displays['page_1'] = [
        'display_plugin' => 'page',
        'id' => 'page_1',
        'display_title' => 'Page',
        'position' => 1,
        'display_options' => ['path' => $page],
      ];
    }
    $view = View::create([
      'id' => $id,
      'label' => $id,
      'base_table' => 'node_field_data',
      'base_field' => 'nid',
      'display' => $displays,
    ]);
    $view->save();
    return $view;
  }

  /**
   * Returns the options of a node field in a view.
   *
   * @param string $field
   *   The node_field_data field.
   * @param string $group_type
   *   The aggregation type.
   * @param array $options
   *   Extra handler options.
   *
   * @return array
   *   The handler options.
   */
  protected function viewsField(string $field, string $group_type, array $options = []): array {
    return $options + [
      'id' => $field,
      'table' => 'node_field_data',
      'field' => $field,
      'entity_type' => 'node',
      'entity_field' => $field,
      'group_type' => $group_type,
      'plugin_id' => 'field',
    ];
  }

  /**
   * Returns the options of a Group Concat filter on the node title.
   *
   * @param string $operator
   *   The string filter operator.
   * @param string $value
   *   The filter value.
   * @param string $group_type
   *   The aggregation type.
   *
   * @return array
   *   The handler options.
   */
  protected function titleFilter(string $operator, string $value = '', string $group_type = 'group_concat'): array {
    return [
      'id' => 'title',
      'table' => 'node_field_data',
      'field' => 'title',
      'entity_type' => 'node',
      'entity_field' => 'title',
      'group_type' => $group_type,
      'operator' => $operator,
      'value' => $value,
      'plugin_id' => 'string',
    ];
  }

}
