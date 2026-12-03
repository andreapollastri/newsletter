<?php

namespace Tests\Feature;

use App\Support\UserLocale;
use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\SplFileInfo;
use Tests\TestCase;

class TranslationsTest extends TestCase
{
    private const string SINGLE_QUOTED = "'((?:[^'\\\\]|\\\\.)*)'";

    public function test_every_supported_language_has_a_translation_file(): void
    {
        foreach (UserLocale::ALLOWED as $locale) {
            $this->assertFileExists(lang_path("{$locale}.json"));
        }
    }

    public function test_all_languages_translate_the_same_texts(): void
    {
        $english = array_keys($this->dictionary('en'));

        foreach (UserLocale::ALLOWED as $locale) {
            $keys = array_keys($this->dictionary($locale));

            $this->assertSame([], array_values(array_diff($english, $keys)), "Texts missing in {$locale}.json");
            $this->assertSame([], array_values(array_diff($keys, $english)), "Texts only in {$locale}.json");
        }
    }

    public function test_every_text_used_by_the_interface_is_translated(): void
    {
        $used = $this->textsUsedByTheInterface();

        $this->assertGreaterThan(400, count($used), 'The scan for translatable texts found too little.');

        foreach (UserLocale::ALLOWED as $locale) {
            $missing = array_values(array_diff($used, array_keys($this->dictionary($locale))));

            $this->assertSame([], $missing, "Texts used by the interface but missing in {$locale}.json");
        }
    }

    public function test_translations_keep_placeholders_and_plural_forms(): void
    {
        $english = $this->dictionary('en');

        foreach (UserLocale::ALLOWED as $locale) {
            foreach ($this->dictionary($locale) as $key => $translation) {
                $this->assertNotSame('', trim($translation), "Empty translation for [{$key}] in {$locale}.json");

                $this->assertSame(
                    $this->placeholders($english[$key]),
                    $this->placeholders($translation),
                    "Placeholders differ for [{$key}] in {$locale}.json",
                );

                $this->assertSame(
                    substr_count($english[$key], '|'),
                    substr_count($translation, '|'),
                    "Plural forms differ for [{$key}] in {$locale}.json",
                );
            }
        }
    }

    public function test_english_texts_are_their_own_translation_for_new_interface_texts(): void
    {
        $english = $this->dictionary('en');

        foreach ($this->textsUsedByTheInterface() as $key) {
            $this->assertSame($key, $english[$key], "English text for [{$key}] differs from its key");
        }
    }

    /**
     * @return array<string, string>
     */
    private function dictionary(string $locale): array
    {
        /** @var array<string, string> $dictionary */
        $dictionary = json_decode(File::get(lang_path("{$locale}.json")), true, flags: JSON_THROW_ON_ERROR);

        return $dictionary;
    }

    /**
     * Texts handed to `t()` / `msg()` in the React interface and to `__()` / `trans_choice()` in PHP.
     *
     * @return list<string>
     */
    private function textsUsedByTheInterface(): array
    {
        $texts = [];

        foreach ($this->files(resource_path('js'), ['ts', 'tsx']) as $file) {
            $isVendoredComponent = str_contains($file->getPathname(), DIRECTORY_SEPARATOR.'components'.DIRECTORY_SEPARATOR.'ui'.DIRECTORY_SEPARATOR);
            $isTest = (bool) preg_match('/\.test\.tsx?$/', $file->getFilename());

            if ($isVendoredComponent || $isTest) {
                continue;
            }

            preg_match_all('/(?<![\w.])(?:t|msg)\(\s*'.self::SINGLE_QUOTED.'/u', $file->getContents(), $matches);

            array_push($texts, ...$matches[1]);
        }

        foreach ([app_path(), resource_path('views'), base_path('routes'), database_path('migrations')] as $directory) {
            foreach ($this->files($directory, ['php']) as $file) {
                $contents = $file->getContents();

                preg_match_all('/(?:\b__|trans_choice|@lang)\(\s*'.self::SINGLE_QUOTED.'/u', $contents, $matches);
                array_push($texts, ...$matches[1]);

                preg_match_all(
                    '/SystemNotification::toEveryone\(\s*'.self::SINGLE_QUOTED.'\s*,\s*'.self::SINGLE_QUOTED.'/u',
                    $contents,
                    $matches,
                );
                array_push($texts, ...$matches[1], ...$matches[2]);
            }
        }

        return array_values(array_unique(array_map(
            fn (string $text): string => str_replace("\\'", "'", $text),
            $texts,
        )));
    }

    /**
     * @param  list<string>  $extensions
     * @return list<SplFileInfo>
     */
    private function files(string $directory, array $extensions): array
    {
        return array_values(array_filter(
            File::allFiles($directory),
            fn (SplFileInfo $file): bool => in_array($file->getExtension(), $extensions, true),
        ));
    }

    /**
     * @return list<string>
     */
    private function placeholders(string $text): array
    {
        preg_match_all('/:[a-zA-Z_]+|\{\{.*?\}\}/', $text, $matches);

        $placeholders = $matches[0];
        sort($placeholders);

        return $placeholders;
    }
}
