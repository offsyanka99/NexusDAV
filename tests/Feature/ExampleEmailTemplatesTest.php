<?php

namespace Tests\Feature;

use App\Services\Mail\MailTemplates;
use Tests\TestCase;

class ExampleEmailTemplatesTest extends TestCase
{
    public function test_every_example_template_is_valid_and_complete(): void
    {
        $templates = app(MailTemplates::class);

        foreach (['en', 'ru'] as $locale) {
            $files = glob(base_path("examples/email-templates/{$locale}/*.md")) ?: [];
            $names = array_map(fn (string $file): string => basename($file, '.md'), $files);
            $expected = array_keys(MailTemplates::DEFINITIONS);
            sort($names);
            sort($expected);

            $this->assertSame($expected, $names, "The {$locale} examples cover every template name.");

            foreach ($files as $file) {
                $name = basename($file, '.md');
                $body = (string) file_get_contents($file);

                $this->assertNull($templates->problem($name, $body), "{$locale}/{$name}");
                $this->assertNotSame('', $templates->preview($name, $body, $locale)['text']);
            }
        }
    }
}
