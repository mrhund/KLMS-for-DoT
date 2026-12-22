<?php

namespace App\Tests\Functional\Mcp;

use App\Entity\News;
use App\Entity\UserAdmin;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Routing\RouterInterface;

class ContentNewsToolsTest extends McpTestCase
{
    public function testContentCreateReadAndPartialUpdate(): void
    {
        $this->initialize(4);
        $created = $this->call('content_create', [
            'title' => 'Eine Seite',
            'content' => '<p>Hallo</p><script>test()</script>',
            'description' => 'Beschreibung',
            'alias' => 'eine-seite',
        ]);
        self::assertSame('Beschreibung', $created['description']);
        self::assertStringContainsString('<script>', $created['content']);
        self::assertSame(Uuid::fromInteger('4')->toString(), $created['authorId']);
        self::assertSame($created['authorId'], $created['modifierId']);
        self::assertStringContainsString('/admin/content/edit/', $created['adminEditUrl']);
        self::assertStringContainsString('/content/', $created['publicUrl']);
        self::assertSame('content_slug', static::getContainer()->get(RouterInterface::class)->match('/content/eine-seite')['_route']);

        $updated = $this->call('content_update', ['id' => $created['id'], 'fields' => [
            'title' => 'Geändert',
            'description' => null,
        ]]);
        self::assertNull($updated['description']);
        self::assertSame($created['content'], $updated['content']);
        self::assertSame('eine-seite', $updated['alias']);
        self::assertSame('Geändert', $this->call('content_get', ['alias' => 'eine-seite'])['title']);
        self::assertSame($updated, $this->call('content_get', ['id' => $created['id']]));
        $cleared = $this->call('content_update', ['id' => $created['id'], 'fields' => ['alias' => null, 'content' => null]]);
        self::assertNull($cleared['alias']);
        self::assertSame('', $cleared['content']);
        $list = $this->call('content_list');
        self::assertSame(1, $list['total']);
        self::assertArrayNotHasKey('content', $list['items'][0]);
    }

    public function testContentValidationErrors(): void
    {
        $this->initialize(4);
        $created = $this->call('content_create', ['title' => 'Seite', 'content' => '', 'alias' => 'belegt']);
        $this->assertToolError('content_create', ['title' => 'Neu', 'content' => '', 'alias' => 'Ungueltig'], 'alias: Only lowercase letters and hyphens are allowed.');
        $result = $this->requestTool('content_create', ['title' => 'Neu', 'content' => '', 'alias' => ' belegt ']);
        self::assertTrue($result['isError'] ?? false);
        $error = json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('alias_taken', $error['error']['code']);
        self::assertSame(['alias'], $error['error']['details']['fields']);
        $this->assertToolError('content_update', ['id' => $created['id'], 'fields' => ['title' => null]], 'title:');
        $this->assertToolError('content_get', ['id' => $created['id'], 'alias' => 'belegt'], 'Provide exactly one of id or alias.');
        $withoutAlias = $this->call('content_create', ['title' => 'Ohne Alias', 'content' => '']);
        self::assertNull($withoutAlias['alias']);
        self::assertNull($withoutAlias['description']);
    }

    public function testContentTracksDifferentAuthorAndModifier(): void
    {
        $this->initialize(4);
        $created = $this->call('content_create', ['title' => 'Seite', 'content' => 'Text']);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $admin = $em->find(UserAdmin::class, Uuid::fromInteger('3'));
        $admin->addPermission('ADMIN_CONTENT');
        $em->flush();
        $em->clear();

        $this->token = $this->createToken(3);
        $updated = $this->call('content_update', ['id' => $created['id'], 'fields' => ['title' => 'Neu']]);
        self::assertSame(Uuid::fromInteger('4')->toString(), $updated['authorId']);
        self::assertSame(Uuid::fromInteger('3')->toString(), $updated['modifierId']);
    }

    public function testContentUpdateReportsAliasCollisionsAndPreservesData(): void
    {
        $this->initialize(4);
        $this->call('content_create', ['title' => 'Belegt', 'content' => '', 'alias' => 'belegt']);
        $page = $this->call('content_create', ['title' => 'Seite', 'content' => 'Text', 'alias' => 'seite']);
        foreach ([[], ['expectedLastModified' => $page['lastModified']]] as $extra) {
            $result = $this->requestTool('content_update', [
                'id' => $page['id'], 'fields' => ['alias' => 'belegt', 'title' => 'Nicht speichern'],
            ] + $extra);
            self::assertTrue($result['isError'] ?? false);
            $error = json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('alias_taken', $error['error']['code']);
            self::assertSame(['alias'], $error['error']['details']['fields']);
            self::assertSame($page, $this->call('content_get', ['id' => $page['id']]));
        }
        $updated = $this->call('content_update', ['id' => $page['id'], 'fields' => ['alias' => 'seite', 'title' => 'Neu']]);
        self::assertSame('Neu', $updated['title']);
    }

    public function testContentAndNewsUseStructuredErrors(): void
    {
        $this->initialize(3);
        $cases = [
            ['content_list', [], 'forbidden', 'You do not have permission to use this tool.'],
            ['news_get', ['id' => 99999], 'not_found', 'News not found.'],
            ['news_update', ['id' => 99999, 'fields' => ['title' => 'Neu']], 'not_found', 'News not found.'],
            ['news_patch', ['id' => 99999, 'edits' => [['oldText' => 'a', 'newText' => 'b']]], 'not_found', 'News not found.'],
            ['news_create', ['title' => 'News', 'content' => '', 'publishedFrom' => 'tomorrow'], 'validation_failed', 'publishedFrom: Expected an ISO 8601 date with an offset.'],
            ['news_create', ['title' => 'News', 'content' => '', 'publishedFrom' => '2025-02-30T12:00:00Z'], 'validation_failed', 'publishedFrom: Invalid date.'],
            ['news_list', ['publishedAfter' => 'tomorrow'], 'validation_failed', 'publishedAfter: Expected an ISO 8601 date with an offset.'],
        ];
        foreach ($cases as [$tool, $arguments, $code, $message]) {
            $result = $this->requestTool($tool, $arguments);
            self::assertTrue($result['isError'] ?? false);
            $error = json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($code, $error['error']['code']);
            self::assertSame($message, $error['error']['message']);
        }
        $this->token = $this->createToken(4);
        foreach ([
            ['content_get', [], 'validation_failed', 'Provide exactly one of id or alias.'],
            ['content_get', ['id' => 99999], 'not_found', 'Content not found.'],
            ['content_update', ['id' => 99999, 'fields' => ['title' => 'Neu']], 'not_found', 'Content not found.'],
            ['content_patch', ['id' => 99999, 'edits' => [['oldText' => 'a', 'newText' => 'b']]], 'not_found', 'Content not found.'],
            ['content_create', ['title' => 'Neu', 'content' => '', 'alias' => 'Ungueltig'], 'validation_failed', 'alias: Only lowercase letters and hyphens are allowed.'],
            ['content_create', ['title' => ' ', 'content' => ''], 'validation_failed', 'title: The title cannot be blank.'],
        ] as [$tool, $arguments, $code, $message]) {
            $result = $this->requestTool($tool, $arguments);
            self::assertTrue($result['isError'] ?? false);
            $error = json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($code, $error['error']['code']);
            self::assertSame($message, $error['error']['message']);
        }
    }

    public function testNewsDatesSanitizationAndImagePreservation(): void
    {
        $this->initialize(3);
        $created = $this->call('news_create', [
            'title' => 'News',
            'content' => '<p>Hallo</p><script>test()</script>',
            'publishedFrom' => '2025-01-02T12:30:45+02:00',
            'publishedTo' => '2025-01-03T12:30:00+02:00',
        ]);
        self::assertStringNotContainsString('<script>', $created['content']);
        $expected = (new \DateTimeImmutable('2025-01-02T12:30:00+02:00'))->setTimezone(new \DateTimeZone('Europe/Vienna'));
        self::assertSame($expected->format(\DateTimeInterface::ATOM), $created['publishedFrom']);
        self::assertSame(Uuid::fromInteger('3')->toString(), $created['authorId']);
        self::assertSame($created['authorId'], $created['modifierId']);

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $news = $em->find(News::class, $created['id']);
        $news->getImage()->setName('example.jpg');
        $em->flush();
        $em->clear();

        $updated = $this->call('news_update', ['id' => $created['id'], 'fields' => ['publishedTo' => null]]);
        self::assertNull($updated['publishedTo']);
        self::assertSame($created['publishedFrom'], $updated['publishedFrom']);
        self::assertTrue($updated['hasImage']);
        self::assertStringEndsWith('/images/news/example.jpg', $updated['imageUrl']);
        self::assertSame($updated, $this->call('news_get', ['id' => $created['id']]));
        $list = $this->call('news_list', ['limit' => 1, 'offset' => 0]);
        self::assertSame(1, $list['total']);
        self::assertArrayNotHasKey('content', $list['items'][0]);
        self::assertSame([], $this->call('news_list', ['limit' => 1, 'offset' => 1])['items']);
    }

    public function testNewsRejectsInvalidDates(): void
    {
        $this->initialize(3);
        $this->assertToolError('news_create', ['title' => 'News', 'content' => '', 'publishedFrom' => 'tomorrow'], 'publishedFrom:');
        $this->assertToolError('news_create', ['title' => 'News', 'content' => '', 'publishedFrom' => '2025-02-30T12:00:00Z'], 'publishedFrom:');
        $this->assertToolError('news_create', ['title' => 'News', 'content' => '', 'publishedFrom' => '2025-01-02T12:00:00+99:99'], 'publishedFrom:');
        $this->assertToolError('news_create', [
            'title' => 'News', 'content' => '',
            'publishedFrom' => '2025-01-02T12:00:00Z',
            'publishedTo' => '2025-01-01T12:00:00Z',
        ], 'publishedTo: This value should be greater than');
    }

    public function testNewsVisibilityWithOpenTimeLimits(): void
    {
        $this->initialize(3);
        $news = $this->call('news_create', ['title' => 'Unbegrenzt', 'content' => '']);
        self::assertNull($news['publishedFrom']);
        self::assertNull($news['publishedTo']);
        self::assertTrue($news['isActive']);

        $future = $this->call('news_create', ['title' => 'Später', 'content' => '', 'publishedFrom' => '2099-01-01T12:00:00Z']);
        self::assertFalse($future['isActive']);
        $past = $this->call('news_create', ['title' => 'Abgelaufen', 'content' => '', 'publishedTo' => '2000-01-01T12:00:00Z']);
        self::assertFalse($past['isActive']);

        $updated = $this->call('news_update', ['id' => $future['id'], 'fields' => ['publishedFrom' => null]]);
        self::assertTrue($updated['isActive']);
    }

    public function testContentListPaginationAndOptionalHtml(): void
    {
        $this->initialize(4);
        $first = $this->call('content_create', ['title' => 'Erste', 'content' => '<p>Erste</p>']);
        $second = $this->call('content_create', ['title' => 'Zweite', 'content' => '<p>Zweite</p>']);
        $all = $this->call('content_list');
        self::assertSame(2, $all['total']);
        self::assertNull($all['limit']);
        self::assertSame(0, $all['offset']);
        self::assertSame([$first['id'], $second['id']], array_column($all['items'], 'id'));
        self::assertSame($first['created'], $all['items'][0]['created']);
        self::assertFalse($all['items'][0]['inMenu']);
        self::assertArrayNotHasKey('content', $all['items'][0]);

        $page = $this->call('content_list', ['limit' => 1, 'offset' => 1, 'includeContent' => true]);
        self::assertSame(2, $page['total']);
        self::assertSame(1, $page['limit']);
        self::assertSame(1, $page['offset']);
        self::assertSame($second['id'], $page['items'][0]['id']);
        self::assertSame($second['content'], $page['items'][0]['content']);
        self::assertSame([], $this->call('content_list', ['offset' => 2])['items']);
    }

    public function testNewsListFiltersBeforePagination(): void
    {
        $this->initialize(3);
        $always = $this->call('news_create', ['title' => 'Treffen 100%', 'content' => '']);
        $atStart = $this->call('news_create', ['title' => 'Treffen Ende', 'content' => '', 'publishedTo' => '2025-01-10T12:00:00Z']);
        $atEnd = $this->call('news_create', ['title' => 'Treffen Beginn', 'content' => '', 'publishedFrom' => '2025-01-20T12:00:00Z']);
        $this->call('news_create', ['title' => 'Treffen davor', 'content' => '', 'publishedTo' => '2025-01-10T11:59:00Z']);
        $this->call('news_create', ['title' => 'Treffen danach', 'content' => '', 'publishedFrom' => '2025-01-20T12:01:00Z']);
        $this->call('news_create', ['title' => 'Anderes', 'content' => '']);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->getConnection()->executeStatement(
            'UPDATE news SET created = ? WHERE id IN (?, ?)',
            ['2024-01-01 00:00:00', $always['id'], $atStart['id']],
        );
        $em->clear();
        $filters = [
            'query' => 'TREFFEN',
            'publishedAfter' => '2025-01-10T13:00:00+01:00',
            'publishedBefore' => '2025-01-20T13:00:00+01:00',
        ];
        $result = $this->call('news_list', $filters + ['limit' => 2]);
        self::assertSame(3, $result['total']);
        self::assertSame(2, $result['limit']);
        self::assertCount(2, $result['items']);
        $next = $this->call('news_list', $filters + ['limit' => 2, 'offset' => 2]);
        self::assertSame(3, $next['total']);
        $ids = array_column(array_merge($result['items'], $next['items']), 'id');
        sort($ids);
        $expected = [$always['id'], $atStart['id'], $atEnd['id']];
        sort($expected);
        self::assertSame($expected, $ids);
        self::assertArrayHasKey('created', $result['items'][0]);
        self::assertArrayHasKey('lastModified', $result['items'][0]);
        self::assertSame(1, $this->call('news_list', ['query' => '100%'])['total']);
        self::assertSame(4, $this->call('news_list', ['activeOnly' => true])['total']);
        $fractional = $this->call('news_list', $filters + ['offset' => 0]);
        $filters['publishedAfter'] = '2025-01-10T12:00:00.001Z';
        self::assertSame($fractional['total'] - 1, $this->call('news_list', $filters)['total']);
        $this->assertToolError('news_list', ['publishedAfter' => '2025-01-20T00:00:00Z', 'publishedBefore' => '2025-01-10T00:00:00Z'], 'validation_failed');
        $this->assertToolError('news_list', ['publishedAfter' => '2025-02-30T00:00:00Z'], 'publishedAfter:');
    }

    public function testNewsPublishedBeforeUsesCreatedWhenStartIsUnset(): void
    {
        $this->initialize(3);
        $older = $this->call('news_create', ['title' => 'Alt', 'content' => '']);
        $boundary = $this->call('news_create', ['title' => 'Grenze', 'content' => '']);
        $newer = $this->call('news_create', ['title' => 'Neu', 'content' => '']);
        $explicit = $this->call('news_create', ['title' => 'Explizit', 'content' => '', 'publishedFrom' => '2024-12-01T00:00:00Z']);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $connection = $em->getConnection();
        $timezone = new \DateTimeZone(date_default_timezone_get());
        foreach ([
            [$older['id'], '2024-12-31T23:59:59Z'],
            [$boundary['id'], '2025-01-01T00:00:00Z'],
            [$newer['id'], '2025-01-01T00:00:01Z'],
            [$explicit['id'], '2026-01-01T00:00:00Z'],
        ] as [$id, $date]) {
            $stored = (new \DateTimeImmutable($date))->setTimezone($timezone)->format('Y-m-d H:i:s');
            $connection->executeStatement('UPDATE news SET created = ? WHERE id = ?', [$stored, $id]);
        }
        $em->clear();

        $result = $this->call('news_list', ['publishedBefore' => '2025-01-01T01:00:00+01:00']);
        $ids = array_column($result['items'], 'id');
        sort($ids);
        $expected = [$older['id'], $boundary['id'], $explicit['id']];
        sort($expected);
        self::assertSame($expected, $ids);
        self::assertSame(3, $result['total']);
    }

    public function testTimestampsUseViennaOffsetsAndSupportConflictChecks(): void
    {
        $originalTimezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
        try {
            $this->initialize(4);
            $page = $this->call('content_create', ['title' => 'Seite', 'content' => 'Alt']);
            $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
            $connection->executeStatement(
                'UPDATE content SET created = ?, last_modified = ? WHERE id = ?',
                ['2025-01-02 12:00:00', '2025-07-02 12:00:00', $page['id']],
            );
            static::getContainer()->get(EntityManagerInterface::class)->clear();
            $page = $this->call('content_get', ['id' => $page['id']]);
            self::assertSame('2025-01-02T13:00:00+01:00', $page['created']);
            self::assertSame('2025-07-02T14:00:00+02:00', $page['lastModified']);
            self::assertSame($page['created'], $this->call('content_list')['items'][0]['created']);
            self::assertSame($page['lastModified'], $this->call('content_list')['items'][0]['lastModified']);
            $updated = $this->call('content_update', [
                'id' => $page['id'], 'fields' => ['title' => 'Neu'], 'expectedLastModified' => $page['lastModified'],
            ]);
            self::assertSame('Neu', $updated['title']);

            $this->token = $this->createToken(3);
            $news = $this->call('news_create', [
                'title' => 'News', 'content' => 'Alt',
                'publishedFrom' => '2025-01-02T12:00:00Z',
                'publishedTo' => '2025-07-02T12:00:00Z',
            ]);
            self::assertSame('2025-01-02T13:00:00+01:00', $news['publishedFrom']);
            self::assertSame('2025-07-02T14:00:00+02:00', $news['publishedTo']);
            $connection->executeStatement(
                'UPDATE news SET created = ?, last_modified = ? WHERE id = ?',
                ['2025-01-02 12:00:00', '2025-07-02 12:00:00', $news['id']],
            );
            static::getContainer()->get(EntityManagerInterface::class)->clear();
            $news = $this->call('news_get', ['id' => $news['id']]);
            self::assertSame('2025-01-02T13:00:00+01:00', $news['created']);
            self::assertSame('2025-07-02T14:00:00+02:00', $news['lastModified']);
            self::assertSame($news, $this->call('news_get', ['id' => $news['id']]));
            $list = $this->call('news_list');
            self::assertSame($news['publishedFrom'], $list['items'][0]['publishedFrom']);
            self::assertSame($news['publishedTo'], $list['items'][0]['publishedTo']);
            self::assertSame($news['created'], $list['items'][0]['created']);
            self::assertSame($news['lastModified'], $list['items'][0]['lastModified']);
            $patched = $this->call('news_patch', [
                'id' => $news['id'], 'edits' => [['oldText' => 'Alt', 'newText' => 'Neu']],
                'expectedLastModified' => $news['lastModified'],
            ]);
            self::assertSame($news['publishedFrom'], $patched['publishedFrom']);
            self::assertSame($news['publishedTo'], $patched['publishedTo']);
            self::assertSame($news['created'], $patched['created']);
        } finally {
            date_default_timezone_set($originalTimezone);
        }
    }

    public function testRoleIsolation(): void
    {
        $this->initialize(3);
        self::assertSame([], $this->call('news_list')['items']);
        $this->assertToolError('content_list', [], 'You do not have permission');
    }

    public function testContentRoleCannotAccessNews(): void
    {
        $this->initialize(4);
        self::assertSame([], $this->call('content_list')['items']);
        $this->assertToolError('news_list', [], 'You do not have permission');
    }

    public function testDiscoveredSchemasDescribePartialUpdates(): void
    {
        $this->initialize(4);
        $this->client->request('POST', '/mcp', [], [], $this->headers(), json_encode([
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/list',
        ], JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $tools = array_column($response['result']['tools'], null, 'name');
        self::assertStringContainsString('DoT-LAN Website (KLMS)', $tools['ping']['description']);
        self::assertStringContainsString('alias_taken', $tools['content_create']['description']);
        self::assertStringContainsString('both are null', $tools['news_create']['description']);
        foreach (['ping', 'content_get', 'news_get'] as $name) {
            self::assertTrue($tools[$name]['annotations']['readOnlyHint']);
        }
        foreach (['content_create', 'content_update', 'content_patch', 'news_create', 'news_update', 'news_patch'] as $name) {
            self::assertStringContainsString('rel="noopener"', $tools[$name]['description']);
        }
        foreach (['content_list', 'content_get', 'content_create', 'content_update', 'news_list', 'news_get', 'news_create', 'news_update'] as $name) {
            self::assertArrayHasKey($name, $tools);
        }
        foreach (['content_update' => 'description', 'news_update' => 'publishedTo'] as $name => $nullableField) {
            $fields = $tools[$name]['inputSchema']['properties']['fields'];
            self::assertSame('object', $fields['type']);
            self::assertSame(['string', 'null'], $fields['properties'][$nullableField]['type']);
            self::assertFalse($fields['additionalProperties']);
            self::assertArrayNotHasKey('required', $fields);
        }

        $this->client->request('POST', '/mcp', [], [], $this->headers(), json_encode([
            'jsonrpc' => '2.0',
            'id' => 4,
            'method' => 'tools/call',
            'params' => ['name' => 'news_update', 'arguments' => [
                'id' => 1,
                'fields' => ['imageFile' => null],
            ]],
        ], JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();
        $invalid = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(-32602, $invalid['error']['code']);
    }

}
