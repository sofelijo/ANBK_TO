<?php

namespace Tests\Unit;

use App\Services\StimulusFontNormalizer;
use PHPUnit\Framework\TestCase;

class StimulusFontNormalizerTest extends TestCase
{
    public function test_only_font_family_changes_in_rich_stimulus(): void
    {
        $normalizer = new StimulusFontNormalizer;
        $rich = '<!--toa-rich--><p style="font-family: Georgia; font-family: serif; font-size: 18px; text-align: justify"><b>α 1/2</b> &amp; <i>bacaan</i></p>';
        $expected = '<!--toa-rich--><p style="font-size: 18px; text-align: justify"><b>α 1/2</b> &amp; <i>bacaan</i></p>';
        $this->assertSame($expected, $normalizer->richText($rich));
        $this->assertSame($expected, $normalizer->richText($expected));
        $this->assertSame('Isi biasa font-family: Georgia;', $normalizer->richText('Isi biasa font-family: Georgia;'));
        $this->assertNull($normalizer->richText(null));
    }
}
