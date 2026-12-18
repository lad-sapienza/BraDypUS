<?php

namespace Tests\Integration;

use Tests\Support\BdusTestCase;
use Image\Derivative;

/**
 * File::transformFile rotates/flips the stored original in place: the pixels really move, the
 * identity (uuid, metadata) stays, the cached derived versions die, and nothing but a plain raster
 * image is touched.
 */
class FileTransformTest extends BdusTestCase
{
    protected function tearDown(): void
    {
        static::$db->exec('DELETE FROM bdus_files WHERE id >= 900');
        $this->setPrivilege(1);
        parent::tearDown();
    }

    /** A 60x40 PNG, red in the top-left corner and blue elsewhere. */
    private function png(string $path): void
    {
        $im = imagecreatetruecolor(60, 40);
        imagefill($im, 0, 0, imagecolorallocate($im, 0, 0, 255));
        imagefilledrectangle($im, 0, 0, 9, 9, imagecolorallocate($im, 255, 0, 0));
        imagepng($im, $path);
        imagedestroy($im);
    }

    private function px(string $path, int $x, int $y): array
    {
        $im  = imagecreatefrompng($path);
        $rgb = imagecolorsforindex($im, imagecolorat($im, $x, $y));
        imagedestroy($im);
        return [$rgb['red'], $rgb['green'], $rgb['blue']];
    }

    private function transform(int $id, string $op): array
    {
        return $this->callController(
            $this->makeController('Bdus\\Controllers\\File', ['fileId' => $id], ['op' => $op]),
            'transformFile'
        );
    }

    public function testRotateRightMovesThePixelsAndPurgesTheDerivedVersions(): void
    {
        $uuid = static::insertFile(900, 'png', 'tr1');
        $path = PROJ_DIR . "files/{$uuid}.png";
        $this->png($path);
        $dir = Derivative::cacheDir(PROJ_DIR, 'thumb');
        @mkdir($dir, 0775, true);
        file_put_contents("{$dir}/{$uuid}.webp", 'x');

        $res = $this->transform(900, 'rotate_right');

        $this->assertSame('ok_file_transformed', $res['code'], json_encode($res));
        $this->assertSame([40, 60], array_slice(getimagesize($path), 0, 2), 'width and height swap');
        $this->assertSame([255, 0, 0], $this->px($path, 39, 0), 'top-left corner goes to top-right');
        $this->assertFileDoesNotExist("{$dir}/{$uuid}.webp");
        $this->assertSame($uuid, \File\Store::uuidOf(static::$db, 900), 'the identity is kept');
        @unlink($path);
    }

    public function testRotateLeftIsTheOppositeOfRotateRight(): void
    {
        $uuid = static::insertFile(900, 'png', 'tr2');
        $path = PROJ_DIR . "files/{$uuid}.png";
        $this->png($path);

        $this->assertSame('ok_file_transformed', $this->transform(900, 'rotate_left')['code']);
        $this->assertSame([255, 0, 0], $this->px($path, 0, 59), 'top-left corner goes to bottom-left');
        @unlink($path);
    }

    public function testFlips(): void
    {
        $uuid = static::insertFile(900, 'png', 'tr3');
        $path = PROJ_DIR . "files/{$uuid}.png";
        $this->png($path);

        $this->assertSame('ok_file_transformed', $this->transform(900, 'flip_h')['code']);
        $this->assertSame([255, 0, 0], $this->px($path, 59, 0));
        $this->assertSame('ok_file_transformed', $this->transform(900, 'flip_v')['code']);
        $this->assertSame([255, 0, 0], $this->px($path, 59, 39));
        $this->assertSame([60, 40], array_slice(getimagesize($path), 0, 2), 'flips keep the size');
        @unlink($path);
    }

    public function testUnknownOperationAndMissingId(): void
    {
        static::insertFile(900, 'png', 'tr4');
        $this->assertSame('parameter_missing', $this->transform(900, 'sharpen')['code']);
        $this->assertSame('parameter_missing', $this->transform(0, 'flip_h')['code']);
    }

    public function testOnlyRasterImagesAreTouched(): void
    {
        $uuid = static::insertFile(900, 'svg', 'tr5');
        $path = PROJ_DIR . "files/{$uuid}.svg";
        file_put_contents($path, '<svg xmlns="http://www.w3.org/2000/svg"/>');

        $this->assertSame('img_not_transformable', $this->transform(900, 'rotate_left')['code']);
        $this->assertSame('<svg xmlns="http://www.w3.org/2000/svg"/>', file_get_contents($path));
        @unlink($path);
    }

    public function testNotEnoughPrivilege(): void
    {
        $uuid = static::insertFile(900, 'png', 'tr6');
        $path = PROJ_DIR . "files/{$uuid}.png";
        $this->png($path);
        $this->setPrivilege(99);

        $this->assertSame('not_enough_privilege', $this->transform(900, 'rotate_left')['code']);
        $this->assertSame([60, 40], array_slice(getimagesize($path), 0, 2));
        @unlink($path);
    }
}
