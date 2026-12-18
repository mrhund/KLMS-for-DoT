<?php

namespace App\Tests\Functional\Mcp;

use App\Entity\Media;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

class MediaToolsTest extends McpTestCase
{
    public function testMediaListFiltersPaginationAndPermissions(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $files = [
            ['Flyer.pdf', 'flyer-abc.pdf', 'application/pdf'],
            ['Flyer.png', 'flyer-abc.png', 'image/png'],
            ['Karte.png', 'karte-xyz.png', 'image/png'],
            ['Sonder%_zeichen.png', 'special.png', 'image/png'],
        ];
        foreach ($files as [$name, $filename, $mime]) {
            $media = (new Media())->setDisplayName($name)->setFileName($filename)->setMimeType($mime);
            $media->setAuthorId(Uuid::fromInteger('4'));
            $media->setModifierId(Uuid::fromInteger('4'));
            $em->persist($media);
        }
        $em->flush();
        $em->getConnection()->executeStatement(
            'UPDATE media SET created = ?, last_modified = ? WHERE display_name = ?',
            ['2025-01-02 12:00:00', '2025-07-02 12:00:00', 'Flyer.png'],
        );
        $em->clear();

        $this->initialize(4);
        $page = $this->call('media_list', ['query' => 'flyer', 'limit' => 1, 'offset' => 1]);
        self::assertSame(2, $page['total']);
        self::assertSame(1, $page['limit']);
        self::assertSame(1, $page['offset']);
        self::assertCount(1, $page['items']);
        $item = $page['items'][0];
        self::assertSame('Flyer.png', $item['displayName']);
        self::assertSame('flyer-abc.png', $item['fileName']);
        self::assertSame('image/png', $item['mimeType']);
        self::assertStringEndsWith('/media/Flyer.png', $item['url']);
        self::assertNotNull($item['id']);
        $timezone = new \DateTimeZone(date_default_timezone_get());
        $vienna = new \DateTimeZone('Europe/Vienna');
        self::assertSame((new \DateTimeImmutable('2025-01-02 12:00:00', $timezone))->setTimezone($vienna)->format(DATE_ATOM), $item['created']);
        self::assertSame((new \DateTimeImmutable('2025-07-02 12:00:00', $timezone))->setTimezone($vienna)->format(DATE_ATOM), $item['lastModified']);
        self::assertArrayNotHasKey('usedIn', $item);
        self::assertArrayNotHasKey('altText', $item);
        self::assertSame(3, $this->call('media_list', ['mimeType' => 'image/png'])['total']);
        self::assertSame(1, $this->call('media_list', ['query' => 'xyz'])['total']);
        $special = $this->call('media_list', ['query' => '%_']);
        self::assertSame(1, $special['total']);
        self::assertStringEndsWith('/media/Sonder%25_zeichen.png', $special['items'][0]['url']);
        self::assertSame(0, $this->call('media_list', ['query' => 'flyer', 'mimeType' => 'audio/ogg'])['total']);
        self::assertSame([], $this->call('media_list', ['offset' => 4])['items']);

        $this->token = $this->createToken(3);
        self::assertSame(4, $this->call('media_list')['total']);
        $this->token = $this->createToken(7);
        $this->assertToolError('media_list', [], 'forbidden');
    }

    public function testMediaListIsAdvertisedAsReadOnly(): void
    {
        $this->initialize(4);
        $this->client->request('POST', '/mcp', [], [], $this->headers(), json_encode([
            'jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list',
        ], JSON_THROW_ON_ERROR));
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $tools = array_column($response['result']['tools'], null, 'name');
        self::assertTrue($tools['media_list']['annotations']['readOnlyHint']);
        self::assertArrayHasKey('mimeType', $tools['media_list']['inputSchema']['properties']);
    }
}
