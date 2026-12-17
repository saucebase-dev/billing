<?php

namespace Modules\Billing\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Text on a theme colour uses that colour's foreground, and theme text colours are drawn
 * whole. `text-white` on `bg-primary` vanished on themes with a light primary (1.17:1 on
 * graphite dark); a faded `text-primary/70` fell under 4.5:1 on most. `secondary` is a
 * surface, not a text colour, and a fixed palette colour has no per-theme pair.
 * `primary` is a fill (light green on mint): accent text uses `text-link`, tested per theme.
 */
class ThemeContrastTest extends TestCase
{
    public function test_text_is_drawn_in_whole_theme_colours(): void
    {
        $tree = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2).'/resources/js', \FilesystemIterator::SKIP_DOTS));

        $offending = [];
        foreach ($tree as $file) {
            if (! preg_match('/(?<!\.stories)\.(vue|tsx)$/', $file->getFilename())) {
                continue;
            }
            if (preg_match_all('/\btext-white\b|\btext-(?:primary|primary-foreground|link)\/\d+|\btext-secondary(?:-light)?(?![\w-])|\btext-(?:red|green|yellow|amber|orange|emerald|blue)-\d{2,3}\b|[\x27"]text-primary[\x27"]/', file_get_contents($file->getPathname()), $m)) {
                $offending[$file->getFilename()] = array_values(array_unique($m[0]));
            }
        }

        $this->assertSame([], $offending);
    }
}
