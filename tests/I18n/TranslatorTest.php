<?php

declare(strict_types=1);

namespace Tms\Tests\I18n;

use PHPUnit\Framework\TestCase;
use Tms\I18n\Translator;
use Tms\Domain\Status\StatusRecord;

final class TranslatorTest extends TestCase
{
    private string $catalogDirectory;

    protected function setUp(): void
    {
        $_SESSION = [];
        $this->catalogDirectory = dirname(__DIR__, 2) . '/resources/i18n';
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    public function testRussianAndEnglishCatalogsHaveExactlyTheSameKeys(): void
    {
        $english = $this->loadCompleteCatalog('en');
        $russian = $this->loadCompleteCatalog('ru');

        $englishKeys = array_keys($english);
        $russianKeys = array_keys($russian);
        sort($englishKeys);
        sort($russianKeys);

        self::assertSame($englishKeys, $russianKeys);
        foreach ($english as $key => $value) {
            self::assertIsString($key);
            self::assertIsString($value);
            self::assertNotSame('', trim($value), 'Empty English translation: ' . $key);
        }
        foreach ($russian as $key => $value) {
            self::assertIsString($key);
            self::assertIsString($value);
            self::assertNotSame('', trim($value), 'Empty Russian translation: ' . $key);
        }
    }

    public function testStandardStatusLabelsFollowLocaleWithoutChangingCustomNames(): void
    {
        $translator = new Translator($this->catalogDirectory, 'ru');
        $inbox = new StatusRecord(12, null, 1, 1, 'Inbox', '', '#64748b', 1, true, false, true);
        $custom = new StatusRecord(15, null, 1, null, 'Inbox', '', '#e01b24', 2, false, false, true);
        $done = new StatusRecord(14, null, 1, 3, 'Готово', '', '#22c55e', 3, false, true, true);
        self::assertSame('Входящие', $translator->statusLabel($inbox));
        self::assertSame('Inbox', $translator->statusLabel($custom));
        $independent = new StatusRecord(16, null, 1, null, 'Done', '', '#22c55e', 4, false, true, true);
        self::assertSame('Done', $translator->statusLabel($independent));
        self::assertSame('Готово', $translator->statusLabel($done));
        self::assertSame('Inbox', $inbox->name);
        $translator->setLocale('en');
        self::assertSame('Done', $translator->statusLabel($done));
        self::assertSame('Inbox', $translator->statusLabel($inbox));
    }

    public function testSessionLocaleOverridesApplicationDefault(): void
    {
        $translator = new Translator($this->catalogDirectory, 'en');

        self::assertSame('Sign in', $translator->trans('auth.title'));
        self::assertSame('Custom fields', $translator->trans('custom_fields.title'));
        self::assertTrue($translator->setLocale('ru'));
        self::assertSame('ru', $translator->locale());
        self::assertSame('Вход', $translator->trans('auth.title'));
        self::assertSame('Дополнительные поля', $translator->trans('custom_fields.title'));
    }

    public function testInvalidLocaleIsRejectedWithoutChangingCurrentLocale(): void
    {
        $translator = new Translator($this->catalogDirectory, 'ru');

        self::assertFalse($translator->setLocale('de'));
        self::assertSame('ru', $translator->locale());
    }

    public function testPluralTranslationUsesRussianIntegerRules(): void
    {
        $translator = new Translator($this->catalogDirectory, 'en');
        self::assertTrue($translator->setLocale('ru'));

        self::assertSame('1 проект', $translator->transPlural('dashboard.team_projects_count', 1));
        self::assertSame('2 проекта', $translator->transPlural('dashboard.team_projects_count', 2));
        self::assertSame('5 проектов', $translator->transPlural('dashboard.team_projects_count', 5));
        self::assertSame('11 проектов', $translator->transPlural('dashboard.team_projects_count', 11));
        self::assertSame('21 проект', $translator->transPlural('dashboard.team_projects_count', 21));
        self::assertSame('22 проекта', $translator->transPlural('dashboard.team_projects_count', 22));
        self::assertSame('25 проектов', $translator->transPlural('dashboard.team_projects_count', 25));
        self::assertSame('111 проектов', $translator->transPlural('dashboard.team_projects_count', 111));
        self::assertSame('112 проектов', $translator->transPlural('dashboard.team_projects_count', 112));
    }

    public function testPluralTranslationUsesEnglishSingularAndPlural(): void
    {
        $translator = new Translator($this->catalogDirectory, 'en');

        self::assertSame('1 project', $translator->transPlural('dashboard.team_projects_count', 1));
        self::assertSame('2 projects', $translator->transPlural('dashboard.team_projects_count', 2));
        self::assertSame('0 projects', $translator->transPlural('dashboard.team_projects_count', 0));
    }

    public function testInterpolationAndMissingKeyFallback(): void
    {
        $translator = new Translator($this->catalogDirectory, 'en');

        self::assertSame('Calendar for September 2026', $translator->trans('calendar.aria', ['month' => 'September 2026']));
        self::assertSame('Invalid value for custom field: Cost.', $translator->trans(
            'validation.custom_field_value_invalid',
            ['field' => 'Cost'],
        ));
        self::assertSame('missing.translation.key', $translator->trans('missing.translation.key'));
    }

    /** @return array<string, string> */
    private function loadCompleteCatalog(string $locale): array
    {
        $catalog = require $this->catalogDirectory . '/' . $locale . '.php';
        self::assertIsArray($catalog);

        $fragmentDirectory = $this->catalogDirectory . '/' . $locale;
        $fragmentFiles = glob($fragmentDirectory . '/*.php') ?: [];
        sort($fragmentFiles, SORT_STRING);
        foreach ($fragmentFiles as $fragmentFile) {
            $fragment = require $fragmentFile;
            self::assertIsArray($fragment);
            foreach ($fragment as $key => $value) {
                self::assertArrayNotHasKey($key, $catalog, 'Duplicate translation key: ' . $key);
                $catalog[$key] = $value;
            }
        }

        return $catalog;
    }
}
