<?php

namespace Drupal\Tests\group_concat\Functional;

use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\group_concat\Traits\GroupConcatTestTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests Group Concat on a views page and in the Views UI.
 *
 * @group group_concat
 */
#[RunTestsInSeparateProcesses]
class GroupConcatViewTest extends BrowserTestBase {

  use GroupConcatTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['node', 'views', 'views_ui', 'group_concat'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['page', 'article'] as $type) {
      NodeType::create(['type' => $type, 'name' => ucfirst($type)])->save();
    }
    foreach (['Alpha', 'Beta & Co', '<em>Gamma</em>'] as $title) {
      Node::create(['type' => 'page', 'title' => $title])->save();
    }
    Node::create(['type' => 'article', 'title' => 'Delta'])->save();
  }

  /**
   * Tests the concatenated titles on a page, escaped, for anonymous users.
   */
  public function testPage(): void {
    $this->createGroupConcatView('gc_page', 'group_concat', [], 'gc-page');
    $this->container->get('router.builder')->rebuild();
    $this->drupalGet('gc-page');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Delta');
    $html = $this->getSession()->getPage()->getContent();
    $this->assertStringContainsString('Beta &amp; Co', $html);
    $this->assertStringContainsString('&lt;em&gt;Gamma&lt;/em&gt;', $html);
    $this->assertStringNotContainsString('<em>Gamma</em>', $html);
    // The three page titles are in one row, separated by commas.
    $this->assertMatchesRegularExpression('/(Alpha|Beta &amp; Co|&lt;em&gt;Gamma&lt;\/em&gt;)(,(Alpha|Beta &amp; Co|&lt;em&gt;Gamma&lt;\/em&gt;)){2}/', $html);
  }

  /**
   * Tests choosing Group Concat in the aggregation settings of a field.
   */
  public function testViewsUi(): void {
    $this->createGroupConcatView('gc_ui', 'group', [], 'gc-ui');
    $this->container->get('router.builder')->rebuild();
    $this->drupalLogin($this->drupalCreateUser(['administer views']));

    $this->drupalGet('admin/structure/views/nojs/handler-group/gc_ui/default/field/title');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->optionExists('options[group_type]', 'group_concat');
    $this->assertSession()->optionExists('options[group_type]', 'group_concat_distinct');
    $this->assertSession()->pageTextContains('Group Concat DISTINCT');
    $this->submitForm(['options[group_type]' => 'group_concat'], 'Apply');
    $this->assertSession()->linkExists('GROUP_CONCAT(Content: Title)');
    $this->submitForm([], 'Save');
    $this->assertSession()->pageTextContains('The view gc_ui has been saved.');

    $field = $this->container->get('entity_type.manager')
      ->getStorage('view')
      ->loadUnchanged('gc_ui')
      ->getDisplay('default')['display_options']['fields']['title'];
    $this->assertSame('group_concat', $field['group_type']);

    $this->drupalGet('gc-ui');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Delta');
    $this->assertSession()->responseContains('Beta &amp; Co');
    $this->assertSession()->responseMatches('/(Alpha|Beta &amp; Co|&lt;em&gt;Gamma&lt;\/em&gt;),/');
  }

}
