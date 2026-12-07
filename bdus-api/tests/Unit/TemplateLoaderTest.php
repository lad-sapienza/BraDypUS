<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Template\Loader;

/**
 * Unit tests for Template\Loader.
 * No database needed — tests file I/O and validation logic only.
 */
class TemplateLoaderTest extends TestCase
{
    private const PROJECTS_ROOT = __DIR__ . '/../../tests/fixtures/';
    private const APP_NAME      = 'bdus_test';
    private const TB_STRIPPED   = 'items';

    // ── Field / plugin lists matching the fixture config ──────────────────

    /** Core field names for items */
    private array $fieldNames = ['id', 'creator', 'name', 'description', 'status'];

    /** Plugin table IDs for items */
    private array $pluginNames = ['tags'];

    // ── load() ────────────────────────────────────────────────────────────

    public function testLoadReturnsNullForMissingFile(): void
    {
        $result = Loader::load(self::APP_NAME, self::TB_STRIPPED, 'does_not_exist', self::PROJECTS_ROOT);
        $this->assertNull($result);
    }

    public function testLoadReturnsArrayForExistingFile(): void
    {
        $result = Loader::load(self::APP_NAME, self::TB_STRIPPED, 'default', self::PROJECTS_ROOT);
        $this->assertIsArray($result);
        $this->assertArrayHasKey('sections', $result);
    }

    // ── listAvailable() ───────────────────────────────────────────────────

    public function testListAvailableReturnsTemplateNames(): void
    {
        $names = Loader::listAvailable(self::APP_NAME, self::TB_STRIPPED, self::PROJECTS_ROOT);
        $this->assertContains('default', $names);
        $this->assertContains('invalid', $names);
        // Must be sorted
        $sorted = $names;
        sort($sorted);
        $this->assertSame($sorted, $names);
    }

    // ── validate() ────────────────────────────────────────────────────────

    public function testValidateValidTemplate(): void
    {
        $tpl = Loader::load(self::APP_NAME, self::TB_STRIPPED, 'default', self::PROJECTS_ROOT);
        $this->assertNotNull($tpl);

        $errors = Loader::validate($tpl, $this->fieldNames, $this->pluginNames);
        $this->assertSame([], $errors, 'Expected no validation errors: ' . implode(', ', $errors));
    }

    public function testValidateReturnErrorForMissingSections(): void
    {
        $errors = Loader::validate([], $this->fieldNames, $this->pluginNames);
        $this->assertNotEmpty($errors);
        $this->assertStringContainsString('sections', $errors[0]);
    }

    public function testValidateReturnErrorForUnknownField(): void
    {
        $tpl = Loader::load(self::APP_NAME, self::TB_STRIPPED, 'invalid', self::PROJECTS_ROOT);
        $this->assertNotNull($tpl);

        $errors = Loader::validate($tpl, $this->fieldNames, $this->pluginNames);
        $this->assertNotEmpty($errors);

        $allErrors = implode(' ', $errors);
        $this->assertStringContainsString('nonexistent_field', $allErrors);
    }

    public function testValidateReturnErrorForInvalidWidth(): void
    {
        $tpl = Loader::load(self::APP_NAME, self::TB_STRIPPED, 'invalid', self::PROJECTS_ROOT);
        $this->assertNotNull($tpl);

        $errors = Loader::validate($tpl, $this->fieldNames, $this->pluginNames);
        $this->assertNotEmpty($errors);

        $allErrors = implode(' ', $errors);
        $this->assertStringContainsString('bad_width', $allErrors);
    }

    public function testValidateReturnErrorForUnknownPlugin(): void
    {
        $tpl = [
            'sections' => [
                [
                    'label'   => 'No Such Plugin',
                    'plugin'  => 'no_such',
                    'content' => [
                        ['field' => 'label', 'width' => '1/1'],
                    ],
                ],
            ],
        ];

        $errors = Loader::validate($tpl, $this->fieldNames, ['tags']);
        $this->assertNotEmpty($errors);
        $allErrors = implode(' ', $errors);
        $this->assertStringContainsString('no_such', $allErrors);
    }

    public function testValidateAcceptsPluginItemsInCoreSection(): void
    {
        $tpl = [
            'sections' => [
                [
                    'label'   => 'Mixed',
                    'content' => [
                        ['field' => $this->fieldNames[0], 'width' => '1/2'],
                        ['plugin' => 'tags', 'field' => '*', 'width' => '1/1'],
                        ['plugin' => 'tags', 'field' => 'any_plugin_field', 'width' => '1/2'],
                    ],
                ],
            ],
        ];

        $this->assertSame([], Loader::validate($tpl, $this->fieldNames, ['tags']));
    }

    public function testValidateRejectsUnknownPluginItemInCoreSection(): void
    {
        $tpl = [
            'sections' => [
                [
                    'label'   => 'Mixed',
                    'content' => [
                        ['plugin' => 'no_such', 'field' => '*', 'width' => '1/1'],
                    ],
                ],
            ],
        ];

        $errors = Loader::validate($tpl, $this->fieldNames, ['tags']);
        $this->assertStringContainsString('unknown_plugin', implode(' ', $errors));
    }

    public function testValidateAcceptsPluginSectionWithEmptyContent(): void
    {
        $tpl = ['sections' => [['label' => 'P', 'plugin' => 'tags', 'content' => []]]];

        $this->assertSame([], Loader::validate($tpl, $this->fieldNames, ['tags']));
    }

    public function testValidateRejectsPluginSectionWithoutContent(): void
    {
        $tpl = ['sections' => [['label' => 'P', 'plugin' => 'tags']]];

        $errors = Loader::validate($tpl, $this->fieldNames, ['tags']);
        $this->assertStringContainsString('content_missing_or_invalid', implode(' ', $errors));
    }

    // ── Per-field options: readonly, hidden, label (interface only) ───────

    private function tpl(array $item, string $kind = 'core'): array
    {
        return match ($kind) {
            'accordion' => ['sections' => [['type' => 'accordion', 'label' => 'S', 'content' => [['label' => 'P', 'fields' => [$item]]]]]],
            'plugin'    => ['sections' => [['label' => 'S', 'plugin' => 'tags', 'content' => [$item]]]],
            default     => ['sections' => [['label' => 'S', 'content' => [$item]]]],
        };
    }

    public function testItemOptionsAreAcceptedOnCoreAndAccordionFields(): void
    {
        $item = ['field' => 'status', 'width' => '1/2', 'readonly' => true, 'hidden' => false, 'label' => 'State of the record'];
        foreach (['core', 'accordion'] as $kind) {
            $this->assertSame([], Loader::validate($this->tpl($item, $kind), $this->fieldNames, $this->pluginNames), $kind);
        }
    }

    public function testItemOptionsAreValidated(): void
    {
        $bad = [
            'invalid_readonly' => ['field' => 'status', 'readonly' => 'yes'],
            'invalid_hidden'   => ['field' => 'status', 'hidden' => 1],
            'invalid_label'    => ['field' => 'status', 'label' => ['x']],
        ];
        foreach ($bad as $code => $item) {
            foreach (['core', 'accordion'] as $kind) {
                $errors = Loader::validate($this->tpl($item, $kind), $this->fieldNames, $this->pluginNames);
                $this->assertCount(1, $errors, "$code $kind");
                $this->assertStringContainsString($code, $errors[0]);
            }
        }
        $long = Loader::validate($this->tpl(['field' => 'status', 'label' => str_repeat('x', 201)]), $this->fieldNames, $this->pluginNames);
        $this->assertStringContainsString('invalid_label', $long[0] ?? '');
        $ctrl = Loader::validate($this->tpl(['field' => 'status', 'label' => "a\nb"]), $this->fieldNames, $this->pluginNames);
        $this->assertStringContainsString('invalid_label', $ctrl[0] ?? '');
    }

    public function testVisibleIfIsValidatedOnItemsPanelsAndSections(): void
    {
        $ok = "status = 'open' and status not empty";
        foreach (['core', 'accordion'] as $kind) {
            $this->assertSame([], Loader::validate($this->tpl(['field' => 'status', 'visible_if' => $ok], $kind), $this->fieldNames, $this->pluginNames), $kind);
            foreach ([5, '', '   ', ['x'], "a\nb", str_repeat('x', 501)] as $bad) {
                $errors = Loader::validate($this->tpl(['field' => 'status', 'visible_if' => $bad], $kind), $this->fieldNames, $this->pluginNames);
                $this->assertStringContainsString('invalid_visible_if', $errors[0] ?? '', $kind);
            }
        }
        $section = ['sections' => [['label' => 'S', 'visible_if' => $ok, 'content' => [['field' => 'status']]]]];
        $this->assertSame([], Loader::validate($section, $this->fieldNames, $this->pluginNames));
        $section['sections'][0]['visible_if'] = 7;
        $this->assertStringContainsString('invalid_visible_if', Loader::validate($section, $this->fieldNames, $this->pluginNames)[0] ?? '');
        $panel = ['sections' => [['type' => 'accordion', 'label' => 'S', 'content' => [['label' => 'P', 'visible_if' => 7, 'fields' => [['field' => 'status']]]]]]];
        $this->assertStringContainsString('invalid_visible_if', Loader::validate($panel, $this->fieldNames, $this->pluginNames)[0] ?? '');
        $inPlugin = Loader::validate($this->tpl(['plugin' => 'tags', 'field' => '*', 'visible_if' => $ok]), $this->fieldNames, $this->pluginNames);
        $this->assertStringContainsString('option_not_supported_on_plugin_item', $inPlugin[0] ?? '');
    }

    public function testItemOptionsAreRefusedOnPluginItems(): void
    {
        $inCore   = Loader::validate($this->tpl(['plugin' => 'tags', 'field' => '*', 'readonly' => true]), $this->fieldNames, $this->pluginNames);
        $inPlugin = Loader::validate($this->tpl(['field' => 'name', 'label' => 'x'], 'plugin'), $this->fieldNames, $this->pluginNames);
        $this->assertStringContainsString('option_not_supported_on_plugin_item', $inCore[0] ?? '');
        $this->assertStringContainsString('option_not_supported_on_plugin_item', $inPlugin[0] ?? '');
    }

    public function testTemplatesWithoutOptionsStillValidate(): void
    {
        $this->assertSame([], Loader::validate($this->tpl(['field' => 'status', 'width' => '1/1']), $this->fieldNames, $this->pluginNames));
    }

    public function testTheDefaultProjectsRootDoesNotDependOnTheWorkingDirectory(): void
    {
        // other tests point the static root at their fixtures: set it aside for this one
        $root     = new \ReflectionProperty(Loader::class, 'projectsRoot');
        $previous = $root->getValue();
        $cwd      = (string) getcwd();
        $root->setValue(null, null);
        chdir('/');
        try {
            $path = Loader::getPath('anyapp', 'anytable', 'default');
        } finally {
            chdir($cwd);
            $root->setValue(null, $previous);
        }
        $this->assertStringStartsWith('/', $path);
        $this->assertStringEndsWith('/projects/anyapp/template/anytable.default.json', $path);
    }
}
