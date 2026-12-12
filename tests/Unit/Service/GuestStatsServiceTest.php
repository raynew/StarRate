<?php

declare(strict_types=1);

namespace OCA\StarRate\Tests\Unit\Service;

use OCA\StarRate\Service\GuestStatsService;
use OCA\StarRate\Service\TagService;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class GuestStatsServiceTest extends TestCase
{
    private static function photo(array $over = []): array
    {
        return array_merge([
            'focal' => 50.0, 'aperture' => 2.8, 'exposure' => 0.004, 'iso' => 400,
            'camera' => 'Fujifilm X-T5', 'lens' => 'XF16-55mmF2.8', 'hour' => 18, 'portrait' => false,
        ], $over);
    }

    public function testExtractReadsTheUsualTags(): void
    {
        $p = GuestStatsService::extract([
            'Make'                => 'Canon',
            'Model'               => 'Canon EOS R5',
            'FocalLength'         => '233/10',
            'FNumber'             => '28/10',
            'ExposureTime'        => '1/250',
            'ISOSpeedRatings'     => [800, 800],
            'UndefinedTag:0xA434' => "XF16-55mmF2.8 R LM WR\0",
            'DateTimeOriginal'    => '2026:06:01 19:42:10',
            'ExifImageWidth'      => 6000,
            'ExifImageLength'     => 4000,
            'Orientation'         => 6,
        ]);

        $this->assertEqualsWithDelta(23.3, $p['focal'], 0.001);
        $this->assertEqualsWithDelta(2.8, $p['aperture'], 0.001);
        $this->assertEqualsWithDelta(0.004, $p['exposure'], 0.0001);
        $this->assertSame(800, $p['iso']);
        $this->assertSame('XF16-55mmF2.8 R LM WR', $p['lens']);
        $this->assertSame('Canon EOS R5', $p['camera'], 'make is not repeated');
        $this->assertSame('FUJIFILM X-T5', GuestStatsService::extract(['Make' => 'FUJIFILM', 'Model' => 'X-T5'])['camera']);
        $this->assertSame('NIKON Z 6_2', GuestStatsService::extract(['Make' => 'NIKON CORPORATION', 'Model' => 'NIKON Z 6_2'])['camera']);
        $this->assertSame(19, $p['hour']);
        $this->assertTrue($p['portrait'], 'rotated by Orientation 6');
    }

    public function testExtractCopesWithMissingOrBrokenValues(): void
    {
        $p = GuestStatsService::extract(['FocalLength' => '0/0', 'FNumber' => 'abc', 'DateTimeOriginal' => '    ']);
        $this->assertSame(
            ['focal' => null, 'aperture' => null, 'exposure' => null, 'iso' => null, 'camera' => null, 'lens' => null, 'hour' => null, 'portrait' => null],
            $p
        );
    }

    public function testFocalWindowFindsTheBusiest15mmRange(): void
    {
        $w = GuestStatsService::focalWindow([16, 23, 24, 28, 33, 35, 85, 85, 200]);
        $this->assertSame(['min' => 23, 'max' => 35, 'hits' => 5, 'total' => 9], $w);
    }

    public function testFocalWindowSingleLength(): void
    {
        $this->assertSame(['min' => 50, 'max' => 50, 'hits' => 3, 'total' => 3], GuestStatsService::focalWindow([50, 50, 50]));
    }

    public function testAggregate(): void
    {
        $stats = GuestStatsService::aggregate([
            self::photo(['focal' => 24.0, 'aperture' => 2.8, 'exposure' => 1 / 250, 'iso' => 200]),
            self::photo(['focal' => 35.0, 'aperture' => 4.0, 'exposure' => 1 / 125, 'iso' => 400, 'hour' => 9]),
            self::photo(['focal' => 33.0, 'aperture' => 2.0, 'exposure' => 1 / 500, 'iso' => 800, 'portrait' => true, 'hour' => 19]),
            self::photo(['focal' => 200.0, 'lens' => 'Other', 'camera' => 'Sony A7 IV', 'hour' => null, 'portrait' => null]),
        ]);

        $this->assertSame(4, $stats['n']);
        $this->assertSame(['min' => 24, 'max' => 35, 'hits' => 3, 'total' => 4], $stats['focal']);
        $this->assertSame(2.8, $stats['aperture']);
        $this->assertSame('1/250', $stats['shutter']);
        $this->assertSame(400, $stats['iso']);
        $this->assertSame(['value' => 'Fujifilm X-T5', 'hits' => 3, 'total' => 4], $stats['camera']);
        $this->assertSame(['value' => 'XF16-55mmF2.8', 'hits' => 3, 'total' => 4], $stats['lens']);
        $this->assertSame(['from' => 18, 'to' => 20, 'hits' => 2, 'total' => 3], $stats['hours']);
        $this->assertSame(['value' => 'landscape', 'hits' => 2, 'total' => 3], $stats['orientation']);
    }

    public function testSingleCameraAndLensAreLeftOut(): void
    {
        $stats = GuestStatsService::aggregate([self::photo(), self::photo(), self::photo()]);
        $this->assertArrayNotHasKey('camera', $stats);
        $this->assertArrayNotHasKey('lens', $stats);
    }

    public function testHourWindow(): void
    {
        // Abends und über Mitternacht
        $this->assertSame(['from' => 17, 'to' => 20, 'hits' => 3, 'total' => 5], GuestStatsService::hourWindow([17, 18, 19, 9, 13]));
        $this->assertSame(['from' => 23, 'to' => 1, 'hits' => 2, 'total' => 3], GuestStatsService::hourWindow([23, 0, 12]));
        // Über den ganzen Tag verteilt: keine Angabe
        $this->assertNull(GuestStatsService::hourWindow([0, 4, 8, 12, 16, 20]));
    }

    public function testTooFewPhotosGiveNoStats(): void
    {
        $this->assertNull(GuestStatsService::aggregate([self::photo(), self::photo()]));
        $this->assertNull(GuestStatsService::aggregate([
            self::photo(), self::photo(),
            ['focal' => null, 'aperture' => null, 'exposure' => null, 'iso' => null, 'camera' => 'X', 'lens' => 'X', 'hour' => 1, 'portrait' => true],
        ]));
    }

    public function testFormatShutter(): void
    {
        $this->assertSame('1/250', GuestStatsService::formatShutter(0.004));
        $this->assertSame('2', GuestStatsService::formatShutter(2.0));
        $this->assertSame('1.5', GuestStatsService::formatShutter(1.5));
    }

    public function testSummariseReadsExifAndSkipsRejectsAndUnrated(): void
    {
        $fixture = __DIR__ . '/../../fixtures/xmp_xap_rating.jpg';

        $tags = $this->createMock(TagService::class);
        $tags->method('getMetadataBatch')->willReturn([
            '1' => ['rating' => 5, 'color' => null, 'pick' => 'none'],
            '2' => ['rating' => 0, 'color' => null, 'pick' => 'pick'],
            '3' => ['rating' => 3, 'color' => null, 'pick' => 'none'],
            '4' => ['rating' => 4, 'color' => null, 'pick' => 'reject'],
            '5' => ['rating' => 0, 'color' => null, 'pick' => 'none'],
        ]);

        $opened = [];
        $folder = $this->createMock(Folder::class);
        $folder->method('getFirstNodeById')->willReturnCallback(function (int $id) use ($fixture, &$opened) {
            $file = $this->createMock(File::class);
            $file->method('getId')->willReturn($id);
            $file->method('fopen')->willReturnCallback(function () use ($fixture, $id, &$opened) {
                $opened[] = $id;
                return fopen($fixture, 'rb');
            });
            return $file;
        });
        $root = $this->createMock(IRootFolder::class);
        $root->method('getUserFolder')->with('owner')->willReturn($folder);

        $service = new GuestStatsService($root, $tags, $this->createMock(LoggerInterface::class));
        $stats   = $service->summarise('owner', [1, 2, 3, 4, 5]);

        $this->assertSame([1, 2, 3], $opened, 'rejects and unrated files are not read');
        $this->assertSame(3, $stats['n']);
        $this->assertSame(['min' => 57, 'max' => 57, 'hits' => 3, 'total' => 3], $stats['focal']);
        $this->assertSame(11.0, $stats['aperture']);
        $this->assertSame('1/125', $stats['shutter']);
        $this->assertSame(200, $stats['iso']);
        $this->assertSame(['from' => 12, 'to' => 13, 'hits' => 3, 'total' => 3], $stats['hours']);
        $this->assertArrayNotHasKey('camera', $stats, 'only one camera');
    }
}
