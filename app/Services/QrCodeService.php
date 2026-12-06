<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Server-side QR codes for the public feedback link (CLAUDE.md §23 A4), rendered by ml/qr.py (segno) and cached
 * as SVG under storage/app/ml/qr (never publicly linked).
 */
class QrCodeService
{
    public function __construct(private MlService $ml)
    {
    }

    /** SVG markup of the QR code for $url. */
    public function svg(string $url): string
    {
        $path = $this->ml->storageRoot('qr/' . hash('sha256', $url) . '.svg');
        if (!File::exists($path)) {
            File::ensureDirectoryExists(dirname($path));
            $result = $this->ml->run('qr.py', ['--data', $url, '--out', $path], 60);
            if (!$result->successful() || !File::exists($path)) {
                throw new RuntimeException('QR code could not be generated: ' . trim($result->errorOutput() ?: $result->output()));
            }
        }
        $svg = File::get($path);
        if (!str_contains($svg, '<svg')) {
            File::delete($path);
            throw new RuntimeException('QR code output is not an SVG image.');
        }

        return $svg;
    }

    /** data: URI for an <img> tag (keeps the SVG out of the page DOM). */
    public function dataUri(string $url): string
    {
        return 'data:image/svg+xml;base64,' . base64_encode($this->svg($url));
    }
}
