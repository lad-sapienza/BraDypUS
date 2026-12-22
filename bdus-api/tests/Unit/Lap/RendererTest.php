<?php

namespace Tests\Unit\Lap;

use Lap\Drawing;
use Lap\LapException;
use Lap\Renderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\LapFixture as F;

/**
 * The SVG of a synthetic rim sherd: radius 100 mm, section from x = -100 to x = -88, 30 mm high.
 */
class RendererTest extends TestCase
{
    private const PROFILE = 'POLYGON((-100 0, -95 0, -88 28, -92 30, -100 10, -100 0))';

    private function drawing(array $sample = [], array $children = [], array $settings = [], array $files = []): array
    {
        return [
            'sample' => $sample + [
                'Profile' => F::geometry(self::PROFILE),
                'Radius'  => 100,
                'Rim'     => 1,
                'Bottom'  => 0,
                'Settings' => ['dtype' => 'DDict', 'value' => ['drawing' => $settings]],
            ],
            'children' => array_map(
                static fn(int $i, array $c): array => ['kind' => $c[0], 'class' => $c[0], 'd' => $c[1], 'tags' => [], 'key' => "k{$i}"],
                array_keys($children),
                $children
            ),
            'map'   => [],
            'files' => $files,
        ];
    }

    private function svg(array $drawing, array $options = [], ?callable $image = null): \SimpleXMLElement
    {
        $xml = simplexml_load_string(Renderer::svg($drawing, $options, $image));
        $this->assertNotFalse($xml);
        $xml->registerXPathNamespace('s', 'http://www.w3.org/2000/svg');

        return $xml;
    }

    /** @return list<string> */
    private function lines(\SimpleXMLElement $svg): array
    {
        return array_map(static fn($p): string => (string) $p['points'], $svg->xpath('//s:polyline'));
    }

    /** @return list<string> */
    private function texts(\SimpleXMLElement $svg): array
    {
        return array_map('strval', $svg->xpath('//s:text'));
    }

    public function testARimIsCompletedWithMirroredContourAxisRimLineAndDiameter(): void
    {
        $lines = $this->lines($this->svg($this->drawing()));

        // The outer contour from the rim to the lowest point, mirrored
        $this->assertContains('100 0 100 10 92 30', $lines);
        // Axis, and the break mark at the bottom only: the rim is preserved
        $this->assertContains('0 0 0 30', $lines);
        $this->assertContains('-1.5 30 1.5 30', $lines);
        $this->assertContains('0 33 0 36', $lines);
        $this->assertNotContains('-1.5 0 1.5 0', $lines);
        // Rim line, stopping 5 mm short of the section
        $this->assertContains('100 0 -95 0', $lines);
        $this->assertContains('20.0', $this->texts($this->svg($this->drawing())));
    }

    public function testWhatAnOverhangingRimHidesIsLeftOutOfTheMirroredContour(): void
    {
        // A lip 10 mm deep: down its face, level inwards, up its underside, then down the neck
        $profile = 'POLYGON((-100 0, -100 10, -98 10, -94 5, -90 8, -80 20, -84 20, -100 0))';
        $drawing = $this->drawing(['Profile' => F::geometry($profile), 'Bottom_Point' => F::geometry('POINT(-80 20)')]);

        // The underside is behind the face: the line jumps level to where the neck shows below the lip
        $this->assertContains('100 0 100 10 98 10 88.333333 10 80 20', $this->lines($this->svg($drawing)));
    }

    public function testTheUndersideOfAPreservedBaseStaysWhole(): void
    {
        // A foot: down to its edge, then slightly up and inwards to the base point
        $profile = 'POLYGON((-100 0, -90 20, -80 19, -84 17, -100 0))';
        $drawing = $this->drawing([
            'Profile' => F::geometry($profile), 'Bottom' => 1, 'Bottom_Point' => F::geometry('POINT(-80 19)'),
        ]);

        $this->assertContains('100 0 90 20 80 19', $this->lines($this->svg($drawing)));
    }

    public function testWithoutRadiusOnlyTheSectionIsDrawn(): void
    {
        $svg = $this->svg($this->drawing(['Radius' => null]));

        $this->assertSame([], $this->lines($svg));
        $this->assertCount(1, $svg->xpath('//s:path[@class="profile"]'));
        $this->assertNotContains('20.0', $this->texts($svg));
    }

    public function testTheSettingsOfTheDrawingAreFollowed(): void
    {
        $svg = $this->svg($this->drawing(settings: ['profile_on_left_side' => false, 'show_diameter_text' => false]));

        $this->assertStringStartsWith('M 100 0 L 95 0', (string) $svg->xpath('//s:path[@class="profile"]')[0]['d']);
        $this->assertContains('-100 0 -100 10 -92 30', $this->lines($svg));
        $this->assertNotContains('20.0', $this->texts($svg));
    }

    public function testEverythingKeepsItsSizeOnPaperAtAnyScale(): void
    {
        $paper = function (int $scale): array {
            $svg = $this->svg($this->drawing(), ['scale' => $scale, 'caption' => 'A']);

            return [
                (float) $svg->xpath('//s:polyline')[0]['stroke-width'] / $scale,
                (float) $svg->xpath('//s:text')[0]['font-size'] / $scale,
                (float) $svg->xpath('//s:g[@id="scalebar"]/s:rect')[1]['height'] / $scale,
            ];
        };

        $this->assertEqualsWithDelta([0.3, 2.5, 1.6], $paper(1), 0.00001);
        $this->assertEqualsWithDelta([0.3, 2.5, 1.6], $paper(3), 0.00001);
        // The object is drawn in its own millimetres: only the page gets smaller
        $this->assertSame(
            (string) $this->svg($this->drawing())->xpath('//s:path')[0]['d'],
            (string) $this->svg($this->drawing(), ['scale' => 3])->xpath('//s:path')[0]['d']
        );
    }

    public function testEachKindOfElementHasItsLayerAndItsStyle(): void
    {
        $drawing = $this->drawing(children: [
            ['Inflection', ['Geometry' => F::geometry('LINESTRING(0 5, 10 5)')]],
            ['Break', ['Geometry' => F::geometry('LINESTRING(0 9, 10 9)'), 'Dashed' => 1]],
            ['Detail', ['Geometry' => F::geometry('LINESTRING(0 2, 2 2)'), 'Line_Color' => '#00ff00']],
        ]);
        $svg = $this->svg($drawing, ['scale' => 2, 'style' => [
            'section'    => ['fill' => 'none', 'colour' => '#112233', 'width' => 0.5],
            'axis'       => ['dash' => 'dotted', 'colour' => '#ff0000'],
            'rim'        => ['visible' => false],
            'inflection' => ['width' => 0.1],
            'break'      => ['dash' => 'dotted'],
            'patterns'   => ['dashed' => [4, 2]],
            'text'       => ['family' => "'Times New Roman', serif", 'size' => 3],
        ]]);

        $one = static fn(string $layer): \SimpleXMLElement => $svg->xpath("//s:g[@id=\"{$layer}\"]/*")[0];
        $this->assertSame(['none', '#112233', '1'], [(string) $one('section')['fill'], (string) $one('section')['stroke'], (string) $one('section')['stroke-width']]);
        $this->assertSame(['#ff0000', '0.6 1.6'], [(string) $one('axis')['stroke'], (string) $one('axis')['stroke-dasharray']]);
        $this->assertSame([], $svg->xpath('//s:g[@id="rim"]'));
        $this->assertSame('0.2', (string) $one('inflection')['stroke-width']);
        $this->assertSame('', (string) $one('inflection')['stroke-dasharray']);
        // Dashed in the drawing, shown as the style says
        $this->assertSame('0.6 1.6', (string) $one('break')['stroke-dasharray']);
        // Without a colour in the style a detail keeps its own
        $this->assertSame('#00ff00', (string) $one('detail')['stroke']);
        $this->assertSame(["'Times New Roman', serif", '6'], [(string) $one('diameter')['font-family'], (string) $one('diameter')['font-size']]);
    }

    public function testTheStyleDecidesOverTheSettingsOfTheDrawing(): void
    {
        $drawing = $this->drawing(settings: ['profile_on_left_side' => true, 'show_diameter_text' => false]);
        $svg = $this->svg($drawing, ['style' => [
            'layout'   => ['side' => 'right'],
            'diameter' => ['visible' => true, 'prefix' => 'Ø ', 'suffix' => ' cm', 'comma' => true],
        ]]);

        $this->assertStringStartsWith('M 100 0 L 95 0', (string) $svg->xpath('//s:path[@class="profile"]')[0]['d']);
        $this->assertContains('Ø 20,0 cm', $this->texts($svg));
    }

    public function testTheNumbersAndTheCaptionKeepClearOfTheScaleBar(): void
    {
        $y = function (array $style): array {
            $svg = $this->svg($this->drawing(), ['caption' => 'A', 'style' => $style]);
            $bar = $svg->xpath('//s:g[@id="scalebar"]/s:rect')[1];

            return [
                (float) $bar['y'] - (float) $svg->xpath('//s:g[@id="caption"]/s:text')[0]['y'],
                // Top of the numbers, 0.72 of the font size above their baseline, from the bar
                (float) $svg->xpath('//s:g[@id="scalebar"]/s:text')[0]['y'] - 0.72 * 2.5 - (float) $bar['y'] - (float) $bar['height'],
            ];
        };

        [$caption, $numbers] = $y([]);
        $this->assertEqualsWithDelta(1.2 + 0.28 * 2.5, $caption, 0.001);
        $this->assertEqualsWithDelta(1.2, $numbers, 0.001);
        $this->assertEqualsWithDelta(3.0, $y(['scalebar' => ['label_gap' => 3]])[1], 0.001);

        $none = $this->svg($this->drawing(), ['caption' => 'A', 'style' => ['scalebar' => ['visible' => false]]]);
        $this->assertSame([], $none->xpath('//s:rect'));
        $this->assertContains('A', $this->texts($none));
    }

    public function testTheCaptionTemplateReadsOnlyTheTemplateAsSyntax(): void
    {
        $values = ['a' => 'A', 'b' => '', 'tricky' => "[{{a}}]\nx"];
        $fill = static fn(string $t): string => \Lap\Caption::fill($t, static fn(string $n): string => $values[$n] ?? '');

        $this->assertSame('A · A', $fill('{{a}}[ · {{b}}] [· {{a}}]'));
        $this->assertSame('x', $fill('x[ {{a}} {{b}}]'));
        $this->assertSame("A\nB", $fill("{{a}}\n{{b}}\n[{{nope}}]\nB"));
        $this->assertSame('[{{a}}] x [note]', $fill('{{tricky}} [note]'));
    }

    public function testAStyleThatCannotBeUsedIsRefused(): void
    {
        $bad = [
            ['nope' => []],
            ['section' => ['nope' => 1]],
            ['section' => ['colour' => 'url(x)']],
            ['section' => ['colour' => '#fff"/><script/>']],
            ['axis' => ['width' => 900]],
            ['axis' => ['dash' => 'wavy']],
            ['text' => ['family' => '"><script/>']],
            ['patterns' => ['dashed' => [0, 1]]],
        ];
        foreach ($bad as $style) {
            try {
                \Lap\Style::resolve($style);
                $this->fail(json_encode($style));
            } catch (LapException $e) {
                $this->assertSame('lap_style_invalid', $e->getMessage());
            }
        }
        // null keeps the default, also where the default is null: a whole style can be sent back
        $this->assertSame(\Lap\Style::defaults(), \Lap\Style::resolve(['axis' => ['width' => null]]));
        $this->assertSame(\Lap\Style::defaults(), \Lap\Style::resolve(\Lap\Style::defaults()));
        // …and as it comes back from JSON, where 2.0 is 2
        $this->assertSame([], \Lap\Style::custom(json_decode(json_encode(\Lap\Style::defaults()), true)));
    }

    public function testNothingFromTheDataBecomesMarkup(): void
    {
        $drawing = $this->drawing(children: [
            ['Annotation', ['Geometry' => F::geometry('POINT(-50 -10)'), 'Name' => "<script>alert(1)</script>\x01"]],
            ['Detail', ['Geometry' => F::geometry('LINESTRING(0 0, 1 1)'), 'Line_Color' => '"/><script/>', 'Dashed' => 1]],
        ]);
        $svg = $this->svg($drawing, ['caption' => '"&<x>']);

        $this->assertSame([], $svg->xpath('//s:script'));
        $this->assertContains('<script>alert(1)</script>', $this->texts($svg));
        $this->assertContains('"&<x>', $this->texts($svg));
        $detail = $svg->xpath('//s:polyline[@stroke-dasharray]')[0];
        $this->assertSame('#000000', (string) $detail['stroke']);
    }

    public function testPhotoIsEmbeddedCutAndPlacedAndCanBeLeftOut(): void
    {
        $drawing = $this->drawing(
            children: [['Photo', [
                'Mask'     => F::geometry('POLYGON((0 0, 10 0, 10 10, 0 0))'),
                'Position' => F::geometry('POINT(-50 40)'),
                'Scale'    => 2,
                'Angle'    => 0,
            ]]],
            files: ['k0|Image' => ['image' => true, 'path' => 'x']]
        );
        // 40x40, red, with a green square from 10 to 20
        $source = imagecreatetruecolor(40, 40);
        imagefill($source, 0, 0, (int) imagecolorallocate($source, 255, 0, 0));
        imagefilledrectangle($source, 10, 10, 20, 20, (int) imagecolorallocate($source, 0, 255, 0));
        ob_start();
        imagepng($source);
        $png = (string) ob_get_clean();
        $image = static fn(): string => $png;

        $svg = $this->svg($drawing, [], $image);
        $img = $svg->xpath('//s:image')[0];
        // p' = centre + scale·(p − centre) + position
        $this->assertSame('matrix(2 0 0 2 -55 35)', (string) $img['transform']);
        $href = (string) $img->attributes('http://www.w3.org/1999/xlink')['href'];
        $this->assertStringStartsWith('data:image/jpeg;base64,', $href);
        $this->assertCount(1, $svg->xpath('//s:clipPath'));
        // Only the rectangle around the mask (0…10, plus a small bleed), in its place
        $this->assertSame(['0', '0', '13', '13'], [(string) $img['x'], (string) $img['y'], (string) $img['width'], (string) $img['height']]);
        $embedded = imagecreatefromstring((string) base64_decode(substr($href, strpos($href, ',') + 1)));
        $this->assertSame([13, 13], [imagesx($embedded), imagesy($embedded)]);
        // …and white outside the mask: the lower left corner is not part of the triangle
        $corner = imagecolorsforindex($embedded, imagecolorat($embedded, 0, 12));
        $this->assertGreaterThan(240, min($corner['red'], $corner['green'], $corner['blue']));

        $this->assertSame([], $this->svg($drawing, ['photo' => false], $image)->xpath('//s:image'));
        $this->assertSame([], $this->svg($drawing, [], static fn(): string => '<svg/>')->xpath('//s:image'));
    }

    public function testADrawingWithoutProfileCannotBeDrawn(): void
    {
        $this->expectException(LapException::class);
        $this->expectExceptionMessage('lap_no_profile');

        Renderer::svg(Drawing::unpack(Drawing::pack($this->drawing(['Profile' => null]))));
    }
}
