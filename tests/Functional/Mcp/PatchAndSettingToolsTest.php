<?php

namespace App\Tests\Functional\Mcp;

use App\Service\SettingService;
use Doctrine\ORM\EntityManagerInterface;

class PatchAndSettingToolsTest extends McpTestCase
{
    public function testContentPatchPreviewSequentialEditsAndAtomicFailures(): void
    {
        $this->initialize(4);
        $created = $this->call('content_create', [
            'title' => 'Seite',
            'alias' => 'patch-test',
            'content' => '<p>Preis: 69 Euro</p><p>aaa</p><script>test()</script>',
        ]);
        $edits = [
            ['oldText' => '69 Euro', 'newText' => '72 Euro'],
            ['oldText' => '72 Euro', 'newText' => '75 Euro'],
        ];
        $preview = $this->call('content_patch', [
            'alias' => 'patch-test',
            'edits' => $edits,
            'expectedLastModified' => $created['lastModified'],
            'dryRun' => true,
        ]);
        self::assertTrue($preview['dryRun']);
        self::assertSame(2, $preview['editsApplied']);
        self::assertStringContainsString('75', $preview['diff']);
        self::assertArrayNotHasKey('content', $preview);
        foreach (['created', 'lastModified', 'authorId', 'modifierId', 'publicUrl', 'adminEditUrl'] as $field) {
            self::assertSame($created[$field], $preview[$field]);
        }
        self::assertSame($created, $this->call('content_get', ['id' => $created['id']]));

        $result = $this->call('content_patch', [
            'id' => $created['id'],
            'edits' => $edits,
            'expectedLastModified' => $created['lastModified'],
        ]);
        self::assertFalse($result['dryRun']);
        self::assertSame($preview['diff'], $result['diff']);
        $saved = $this->call('content_get', ['id' => $created['id']]);
        self::assertStringContainsString('75 Euro', $saved['content']);
        self::assertStringContainsString('<script>', $saved['content']);

        $unicode = $this->call('content_patch', [
            'id' => $created['id'],
            'edits' => [['oldText' => '75 Euro', 'newText' => 'ö']],
            'dryRun' => true,
        ]);
        self::assertStringContainsString('ö', $unicode['diff']);

        $this->assertErrorCode('content_patch', [
            'id' => $created['id'],
            'edits' => [
                ['oldText' => '75 Euro', 'newText' => '80 Euro'],
                ['oldText' => 'missing', 'newText' => ''],
            ],
        ], 'no_match', ['editIndex' => 1]);
        $this->assertErrorCode('content_patch', [
            'id' => $created['id'],
            'edits' => [['oldText' => 'aa', 'newText' => 'x']],
        ], 'ambiguous_match', ['editIndex' => 0, 'count' => 2]);
        self::assertSame($saved, $this->call('content_get', ['id' => $created['id']]));
        $this->assertErrorCode('content_patch', [
            'id' => $created['id'], 'alias' => 'patch-test',
            'edits' => [['oldText' => '75', 'newText' => '80']],
        ], 'validation_failed');
    }

    public function testNewsPatchUsesExistingHtmlProcessing(): void
    {
        $this->initialize(3);
        $created = $this->call('news_create', ['title' => 'News', 'content' => '<p>Alt</p>']);
        $args = [
            'id' => $created['id'],
            'edits' => [['oldText' => 'Alt', 'newText' => 'Neu<script>bad()</script>']],
            'expectedLastModified' => $created['lastModified'],
        ];
        $preview = $this->call('news_patch', $args + ['dryRun' => true]);
        self::assertStringNotContainsString('script', $preview['diff']);
        self::assertSame($created, $this->call('news_get', ['id' => $created['id']]));
        $result = $this->call('news_patch', $args);
        self::assertSame($preview['diff'], $result['diff']);
        self::assertArrayNotHasKey('content', $result);
        $saved = $this->call('news_get', ['id' => $created['id']]);
        self::assertStringContainsString('Neu', $saved['content']);
        self::assertStringNotContainsString('script', $saved['content']);
        $this->assertErrorCode('news_patch', ['id' => 99999, 'edits' => $args['edits']], 'not_found');
    }

    public function testPatchDiffShowsUnicodeContextAndMultipleChanges(): void
    {
        $this->initialize(4);
        $prefix = str_repeat('ä', 60);
        $suffix = str_repeat('ö', 60);
        $page = $this->call('content_create', [
            'title' => 'Seite',
            'content' => '<p>'.$prefix.' DoT-LAN26 und Preis 69 '.$suffix.'</p>',
        ]);
        $args = [
            'id' => $page['id'],
            'edits' => [
                ['oldText' => 'DoT-LAN26', 'newText' => 'DoT-LAN27'],
                ['oldText' => 'Preis 69', 'newText' => 'Preis 75'],
            ],
        ];
        $preview = $this->call('content_patch', $args + ['dryRun' => true]);
        $diff = $preview['diff'];
        self::assertStringContainsString('DoT-LAN26 und Preis 69', $diff);
        self::assertStringContainsString('DoT-LAN27 und Preis 75', $diff);
        self::assertStringContainsString(str_repeat('ä', 40), $diff);
        self::assertStringContainsString(str_repeat('ö', 40), $diff);
        self::assertStringNotContainsString($prefix, $diff);
        self::assertStringNotContainsString($suffix, $diff);
        self::assertTrue(mb_check_encoding($diff, 'UTF-8'));
        self::assertSame($diff, $this->call('content_patch', $args)['diff']);
    }

    public function testNewsPatchDiffIncludesContextAndHandlesNoChange(): void
    {
        $this->initialize(3);
        $news = $this->call('news_create', ['title' => 'News', 'content' => '<p>DoT-LAN26</p>']);
        $args = ['id' => $news['id'], 'edits' => [['oldText' => 'DoT-LAN26', 'newText' => 'DoT-LAN27']]];
        $preview = $this->call('news_patch', $args + ['dryRun' => true]);
        self::assertSame("- <p>DoT-LAN26</p>\n+ <p>DoT-LAN27</p>", $preview['diff']);
        self::assertSame($preview['diff'], $this->call('news_patch', $args)['diff']);
        $same = $this->call('news_patch', [
            'id' => $news['id'], 'edits' => [['oldText' => 'DoT-LAN27', 'newText' => 'DoT-LAN27']], 'dryRun' => true,
        ]);
        self::assertSame('', $same['diff']);
    }

    public function testPatchDiffHandlesInsertionsDeletionsAndLineBreaks(): void
    {
        $this->initialize(4);
        $page = $this->call('content_create', ['title' => 'Seite', 'content' => "<p>Alt\nText</p>"]);
        $insert = $this->call('content_patch', [
            'id' => $page['id'], 'edits' => [['oldText' => 'Alt', 'newText' => 'Alt neu']], 'dryRun' => true,
        ]);
        self::assertSame("- <p>Alt\n- Text</p>\n+ <p>Alt neu\n+ Text</p>", $insert['diff']);
        $delete = $this->call('content_patch', [
            'id' => $page['id'], 'edits' => [['oldText' => 'Alt', 'newText' => '']], 'dryRun' => true,
        ]);
        self::assertSame("- <p>Alt\n- Text</p>\n+ <p>\n+ Text</p>", $delete['diff']);
    }

    public function testUpdatesAndPatchesRejectStaleOrInvalidTimestamps(): void
    {
        $this->initialize(4);
        $created = $this->call('content_create', ['title' => 'Seite', 'content' => '<p>Alt</p>']);
        $stale = '2000-01-01T00:00:00+01:00';
        foreach ([
            ['content_update', ['id' => $created['id'], 'fields' => ['title' => 'Neu']]],
            ['content_patch', ['id' => $created['id'], 'edits' => [['oldText' => 'Alt', 'newText' => 'Neu']]]],
        ] as [$tool, $arguments]) {
            $error = $this->assertErrorCode($tool, $arguments + ['expectedLastModified' => $stale], 'conflict');
            self::assertEquals(new \DateTimeImmutable($created['lastModified']), new \DateTimeImmutable($error['details']['currentLastModified']));
            self::assertSame($created['modifierId'], $error['details']['modifierId']);
            $this->assertErrorCode($tool, $arguments + ['expectedLastModified' => 'tomorrow'], 'validation_failed');
        }
        self::assertSame($created, $this->call('content_get', ['id' => $created['id']]));
        $equivalent = (new \DateTimeImmutable($created['lastModified']))->setTimezone(new \DateTimeZone('+02:00'))->format(\DateTimeInterface::ATOM);
        $updated = $this->call('content_update', [
            'id' => $created['id'], 'fields' => ['title' => 'Neu'], 'expectedLastModified' => $equivalent,
        ]);
        self::assertSame('Neu', $updated['title']);

        $this->token = $this->createToken(3);
        $news = $this->call('news_create', ['title' => 'News', 'content' => '<p>Alt</p>']);
        foreach ([
            ['news_update', ['id' => $news['id'], 'fields' => ['title' => 'Neu']]],
            ['news_patch', ['id' => $news['id'], 'edits' => [['oldText' => 'Alt', 'newText' => 'Neu']]]],
        ] as [$tool, $arguments]) {
            $this->assertErrorCode($tool, $arguments + ['expectedLastModified' => $stale], 'conflict');
        }
        self::assertSame($news, $this->call('news_get', ['id' => $news['id']]));
        $updated = $this->call('news_update', [
            'id' => $news['id'], 'fields' => ['title' => 'Neu'], 'expectedLastModified' => $news['lastModified'],
        ]);
        self::assertSame('Neu', $updated['title']);
    }

    public function testConflictRefreshesChangesMadeOutsideMcp(): void
    {
        $this->initialize(4);
        $created = $this->call('content_create', ['title' => 'Seite', 'content' => '<p>Alt</p>']);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->getConnection()->executeStatement(
            'UPDATE content SET content = ?, last_modified = ? WHERE id = ?',
            ['<p>Extern geändert</p>', '2001-02-03 04:05:06', $created['id']],
        );
        $error = $this->assertErrorCode('content_patch', [
            'id' => $created['id'],
            'edits' => [['oldText' => 'Alt', 'newText' => 'Neu']],
            'expectedLastModified' => $created['lastModified'],
        ], 'conflict');
        self::assertEquals(
            new \DateTimeImmutable('2001-02-03 04:05:06', new \DateTimeZone(date_default_timezone_get())),
            new \DateTimeImmutable($error['details']['currentLastModified']),
        );
        self::assertSame('<p>Extern geändert</p>', $this->call('content_get', ['id' => $created['id']])['content']);
    }

    public function testRejectedGuardedUpdateDoesNotLeakIntoLaterWrites(): void
    {
        $this->initialize(4);
        $page = $this->call('content_create', ['title' => 'Original', 'content' => 'Text', 'alias' => 'original']);
        $other = $this->call('content_create', ['title' => 'Andere', 'content' => 'Text', 'alias' => 'andere']);
        $result = $this->requestTool('content_update', [
            'id' => $page['id'],
            'fields' => ['title' => 'Nicht speichern', 'alias' => 'andere'],
            'expectedLastModified' => $page['lastModified'],
        ]);
        self::assertTrue($result['isError'] ?? false);
        $this->call('content_update', ['id' => $other['id'], 'fields' => ['title' => 'Gespeichert']]);
        self::assertSame($page, $this->call('content_get', ['id' => $page['id']]));
    }

    public function testSettingsListGetAndPermissions(): void
    {
        $this->initialize(4);
        $settings = static::getContainer()->get(SettingService::class);
        $value = str_repeat('ä', 201);
        self::assertTrue($settings->set('site.title', $value));
        $list = $this->call('setting_list', ['group' => 'site', 'query' => 'site.title']);
        $items = array_column($list['items'], null, 'key');
        self::assertGreaterThanOrEqual(1, $list['total']);
        self::assertSame(str_repeat('ä', 200), $items['site.title']['value']);
        self::assertTrue($items['site.title']['valueTruncated']);
        self::assertSame('string', $items['site.title']['type']);
        self::assertArrayNotHasKey('secret', $items['site.title']);
        $setting = $this->call('setting_get', ['key' => 'site.title']);
        self::assertSame($value, $setting['value']);
        self::assertNotNull($setting['lastModified']);
        self::assertArrayNotHasKey('secret', $setting);
        self::assertArrayNotHasKey('label', $setting);
        self::assertSame('Titel der Seite', $setting['description']);
        self::assertArrayNotHasKey('modifierId', $setting);
        $previewText = 'SAVE THE DATE DoT-LAN 2k27 24. - 26. September 2027';
        self::assertTrue($settings->set('site.prepage.text', $previewText));
        $preview = $this->call('setting_get', ['key' => 'site.prepage.text']);
        self::assertSame('site.prepage.text', $preview['key']);
        self::assertSame('Text der Vorschau-Seite', $preview['description']);
        self::assertSame($previewText, $preview['value']);
        $matches = array_column($this->call('setting_list', ['query' => 'VORSCHAU-SEITE'])['items'], null, 'key');
        self::assertArrayNotHasKey('label', $matches['site.prepage.text']);
        self::assertSame('Text der Vorschau-Seite', $matches['site.prepage.text']['description']);
        self::assertSame($previewText, $matches['site.prepage.text']['value']);
        self::assertSame('1', $this->call('setting_get', ['key' => 'site.registration.enabled'])['value']);
        $all = array_column($this->call('setting_list')['items'], null, 'key');
        self::assertSame('money', $all['lan.signup.price']['type']);
        self::assertSame('file', $all['style.logo']['type']);
        $this->assertErrorCode('setting_get', ['key' => 'unknown'], 'not_found');

        $this->token = $this->createToken(3);
        $this->assertToolError('setting_list', [], 'You do not have permission');
        $this->assertToolError('setting_get', ['key' => 'site.title'], 'You do not have permission');
        $this->assertToolError('content_patch', ['id' => 1, 'edits' => [['oldText' => 'a', 'newText' => 'b']]], 'You do not have permission');
    }

    public function testToolDiscoveryDescribesNewArguments(): void
    {
        $this->initialize(4);
        $this->client->request('POST', '/mcp', [], [], $this->headers(), json_encode([
            'jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list',
        ], JSON_THROW_ON_ERROR));
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $tools = array_column($response['result']['tools'], null, 'name');
        foreach (['content_patch', 'news_patch'] as $name) {
            $schema = $tools[$name]['inputSchema']['properties'];
            self::assertSame(1, $schema['edits']['minItems']);
            self::assertSame(50, $schema['edits']['maxItems']);
            self::assertSame(['oldText', 'newText'], $schema['edits']['items']['required']);
            self::assertArrayHasKey('dryRun', $schema);
            self::assertArrayHasKey('expectedLastModified', $schema);
        }
        foreach (['content_update', 'news_update'] as $name) {
            self::assertArrayHasKey('expectedLastModified', $tools[$name]['inputSchema']['properties']);
        }
        foreach (['setting_list', 'setting_get'] as $name) {
            self::assertTrue($tools[$name]['annotations']['readOnlyHint']);
        }
    }

    private function assertErrorCode(string $tool, array $arguments, string $code, array $details = []): array
    {
        $result = $this->requestTool($tool, $arguments);
        self::assertTrue($result['isError'] ?? false, json_encode($result));
        $error = json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR)['error'];
        self::assertSame($code, $error['code']);
        foreach ($details as $key => $value) {
            self::assertSame($value, $error['details'][$key]);
        }

        return $error;
    }
}
