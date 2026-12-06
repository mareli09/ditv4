<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

class NoLlmTest extends TestCase
{
    public function test_no_external_ai_integration_remains(): void
    {
        $needle = 'open' . 'ai'; // split so this file does not match itself
        $hits = [];
        foreach (['app', 'config', 'resources', 'routes', 'tests'] as $dir) {
            foreach (File::allFiles(base_path($dir)) as $file) {
                if (stripos($file->getContents(), $needle) !== false) {
                    $hits[] = $file->getRelativePathname();
                }
            }
        }
        $this->assertSame([], $hits, 'LLM references found in: ' . implode(', ', $hits));
        $this->assertStringNotContainsStringIgnoringCase($needle, File::get(base_path('composer.json')));
        $this->assertStringNotContainsStringIgnoringCase($needle, File::get(base_path('.env.example')));
    }
}
