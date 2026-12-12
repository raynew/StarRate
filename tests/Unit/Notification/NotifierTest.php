<?php

declare(strict_types=1);

namespace OCA\StarRate\Tests\Unit\Notification;

use OCA\StarRate\Notification\Notifier;
use OCA\StarRate\Service\GuestActivityNotifier;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\UnknownNotificationException;
use PHPUnit\Framework\TestCase;

class NotifierTest extends TestCase
{
    private Notifier $notifier;
    /** @var array<string,string> */
    private array $parsed = [];

    protected function setUp(): void
    {
        $l = $this->createMock(IL10N::class);
        $l->method('t')->willReturnCallback(fn($text, $params = []) => vsprintf($text, (array) $params));
        $l->method('n')->willReturnCallback(
            fn($singular, $plural, $count, $params = []) =>
                vsprintf(str_replace('%n', (string) $count, $count === 1 ? $singular : $plural), $params)
        );
        $factory = $this->createMock(IFactory::class);
        $factory->method('get')->willReturn($l);

        $url = $this->createMock(IURLGenerator::class);
        $url->method('linkToRouteAbsolute')->willReturnCallback(
            fn($route, $params = []) => $route . ($params ? '?' . http_build_query($params) : '')
        );
        $url->method('imagePath')->willReturn('/apps/starrate/img/app.svg');
        $url->method('getAbsoluteURL')->willReturnArgument(0);

        $this->notifier = new Notifier($factory, $url);
    }

    private function notification(array $params, string $app = 'starrate', string $subject = GuestActivityNotifier::SUBJECT): INotification
    {
        $n = $this->createMock(INotification::class);
        $n->method('getApp')->willReturn($app);
        $n->method('getSubject')->willReturn($subject);
        $n->method('getSubjectParameters')->willReturn($params);
        foreach (['setParsedSubject' => 'subject', 'setParsedMessage' => 'message', 'setLink' => 'link', 'setIcon' => 'icon'] as $m => $k) {
            $n->method($m)->willReturnCallback(function ($v) use ($n, $k) {
                $this->parsed[$k] = $v;
                return $n;
            });
        }
        return $n;
    }

    public function testPluralSubjectAndFolderLink(): void
    {
        $this->notifier->prepare(
            $this->notification(['guest' => 'Jane', 'count' => 50, 'folder' => 'Shooting-2024', 'path' => '/Fotos/Shooting-2024']),
            'de'
        );

        $this->assertSame('Jane hat 50 Bilder in Shooting-2024 bewertet', $this->parsed['subject']);
        $this->assertSame('Zeit, die Metadaten zu synchronisieren.', $this->parsed['message']);
        $this->assertSame('starrate.gallery.folder?path=' . urlencode('Fotos/Shooting-2024'), $this->parsed['link']);
    }

    public function testSingularAndUnknownGuestAndRootLink(): void
    {
        $this->notifier->prepare(
            $this->notification(['guest' => '', 'count' => 1, 'folder' => '/', 'path' => '']),
            'de'
        );

        $this->assertSame('Ein Gast hat 1 Bild in / bewertet', $this->parsed['subject']);
        $this->assertSame('starrate.gallery.index', $this->parsed['link']);
    }

    public function testForeignNotificationIsRejected(): void
    {
        $this->expectException(UnknownNotificationException::class);
        $this->notifier->prepare($this->notification([], 'files'), 'de');
    }

    public function testStatsAreAddedToTheMessage(): void
    {
        $this->notifier->prepare(
            $this->notification(['guest' => 'Jane', 'count' => 12, 'folder' => 'F', 'path' => '/F', 'stats' => [
                'n'           => 12,
                'hours'       => ['from' => 17, 'to' => 20, 'hits' => 9, 'total' => 12],
                'focal'       => ['min' => 24, 'max' => 35, 'hits' => 9, 'total' => 12],
                'camera'      => ['value' => 'Fujifilm X-T5', 'hits' => 8, 'total' => 12],
                'lens'        => ['value' => 'XF16-55mmF2.8', 'hits' => 8, 'total' => 12],
                'aperture'    => 2.8,
                'shutter'     => '1/250',
                'iso'         => 400,
                'orientation' => ['value' => 'landscape', 'hits' => 10, 'total' => 12],
            ]]),
            'de'
        );

        $this->assertSame(
            "Zeit, die Metadaten zu synchronisieren.\n\n"
            . "Aus 12 Favoriten mit Kameradaten:\n"
            . "Meist zwischen 17:00 und 20:00 Uhr aufgenommen (75%).\n"
            . "Lieblingsbrennweite: 24-35 mm (75%).\n"
            . "Lieblingskamera: Fujifilm X-T5 (67%).\n"
            . "Lieblingsobjektiv: XF16-55mmF2.8 (67%).\n"
            . "Typische Einstellungen: f/2.8, 1/250 s, ISO 400.\n"
            . "Meist Querformat (83%).",
            $this->parsed['message']
        );
    }

    public function testSingleFocalLengthAndPartialStats(): void
    {
        $this->notifier->prepare(
            $this->notification(['guest' => 'Jane', 'count' => 3, 'folder' => 'F', 'path' => '/F', 'stats' => [
                'n'        => 3,
                'focal'    => ['min' => 50, 'max' => 50, 'hits' => 3, 'total' => 3],
                'aperture' => 8.0,
            ]]),
            'de'
        );

        $this->assertSame(
            "Zeit, die Metadaten zu synchronisieren.\n\nAus 3 Favoriten mit Kameradaten:\n"
            . "Lieblingsbrennweite: 50 mm (100%).\nTypische Einstellungen: f/8.",
            $this->parsed['message']
        );
    }

    public function testWithoutStatsTheMessageIsUnchanged(): void
    {
        $this->notifier->prepare(
            $this->notification(['guest' => 'Jane', 'count' => 3, 'folder' => 'F', 'path' => '/F', 'stats' => null]),
            'de'
        );
        $this->assertSame('Zeit, die Metadaten zu synchronisieren.', $this->parsed['message']);
    }
}
