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

    public function testTheScaleChangesThePageNotThePrintedLineWidth(): void
    {
        $full  = $this->svg($this->drawing());
        $third = $this->svg($this->drawing(), ['scale' => 3]);

        $this->assertSame((string) $full['viewBox'], (string) $third['viewBox']);
        $this->assertEqualsWithDelta((float) $full['width'] / 3, (float) $third['width'], 0.001);
        $this->assertSame('0.3', (string) $full->xpath('//s:polyline')[0]['stroke-width']);
        $this->assertSame('0.9', (string) $third->xpath('//s:polyline')[0]['stroke-width']);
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
