<?php

namespace App\Tests\Functional\Mcp;

use App\Entity\Content;
use App\Entity\Faq;
use App\Entity\Navigation;
use App\Entity\NavigationNodeContent;
use App\Entity\NavigationNodeEmpty;
use App\Entity\NavigationNodeGeneric;
use App\Entity\NavigationNodeRoot;
use App\Entity\NavigationNodeTeamsite;
use App\Entity\News;
use App\Entity\Teamsite;
use App\Service\NavigationService;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

class MenuFaqToolsTest extends McpTestCase
{
    public function testFaqCreateUsesDefaultsAndExistingHtmlProcessing(): void
    {
        $this->initialize(4);
        $created = $this->call('faq_create', [
            'question' => 'Wann?', 'answer' => '<p>Jetzt</p><script>bad()</script>',
        ]);
        self::assertIsInt($created['id']);
        self::assertSame('Wann?', $created['question']);
        self::assertStringContainsString('Jetzt', $created['answer']);
        self::assertStringNotContainsString('script', $created['answer']);
        self::assertSame(0, $created['priority']);
        self::assertTrue($created['active']);

        $inactive = $this->call('faq_create', [
            'question' => 'Wo?', 'answer' => '', 'priority' => 3, 'active' => false,
        ]);
        self::assertSame('', $inactive['answer']);
        self::assertSame(3, $inactive['priority']);
        self::assertFalse($inactive['active']);
        self::assertSame([$created, $inactive], $this->call('faq_list')['items']);
        self::assertSame([$created], $this->call('faq_list', ['activeOnly' => true])['items']);

        $this->assertToolError('faq_create', ['question' => '   ', 'answer' => 'Text'], 'validation_failed');
        self::assertSame(2, $this->call('faq_list')['total']);
    }

    public function testFaqListUpdateAndPatch(): void
    {
        $this->initialize(4);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $first = (new Faq())->setQuestion('Erste Frage')->setAnswer('<p>Preis 69 Euro</p>')->setPriority(1);
        $second = (new Faq())->setQuestion('Zweite Frage')->setAnswer('<p>Antwort</p>')->setPriority(2)->setActive(false);
        $em->persist($first);
        $em->persist($second);
        $em->flush();
        $list = $this->call('faq_list', ['limit' => 1, 'offset' => 1]);
        self::assertSame(2, $list['total']);
        self::assertSame($second->getId(), $list['items'][0]['id']);
        self::assertSame(1, $this->call('faq_list', ['activeOnly' => true])['total']);

        $updated = $this->call('faq_update', [
            'id' => $first->getId(), 'fields' => ['priority' => 3, 'active' => false],
        ]);
        self::assertSame('Erste Frage', $updated['question']);
        self::assertSame('<p>Preis 69 Euro</p>', $updated['answer']);
        self::assertSame(3, $updated['priority']);
        self::assertFalse($updated['active']);

        $args = [
            'id' => $first->getId(),
            'edits' => [
                ['oldText' => '69 Euro', 'newText' => '72 Euro'],
                ['oldText' => '72 Euro', 'newText' => '75 Euro<script>bad()</script>'],
            ],
        ];
        $preview = $this->call('faq_patch', $args + ['dryRun' => true]);
        self::assertTrue($preview['dryRun']);
        self::assertStringNotContainsString('script', $preview['diff']);
        self::assertStringContainsString('Preis 69 Euro', $preview['diff']);
        self::assertStringContainsString('Preis 75 Euro', $preview['diff']);
        self::assertSame($updated, $this->call('faq_list', ['limit' => 1, 'offset' => 1])['items'][0]);
        $saved = $this->call('faq_patch', $args);
        self::assertSame($preview['diff'], $saved['diff']);
        self::assertArrayNotHasKey('answer', $saved);
        $actual = $this->call('faq_list', ['limit' => 1, 'offset' => 1])['items'][0];
        self::assertStringContainsString('75 Euro', $actual['answer']);
        self::assertStringNotContainsString('script', $actual['answer']);

        $this->assertToolError('faq_patch', [
            'id' => $first->getId(),
            'edits' => [['oldText' => '75', 'newText' => '80'], ['oldText' => 'missing', 'newText' => 'x']],
        ], 'no_match');
        self::assertSame($actual, $this->call('faq_list', ['limit' => 1, 'offset' => 1])['items'][0]);
        $this->assertToolError('faq_update', ['id' => 99999, 'fields' => ['question' => 'x']], 'not_found');
    }

    public function testMenuListAndAtomicOperations(): void
    {
        $this->initialize(4);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertSame(['menus' => []], $this->call('menu_list'));
        self::assertSame(['items' => []], $this->call('teamsite_list'));
        self::assertSame(0, $em->getRepository(Navigation::class)->count([]));
        [$menu, $group, $child, $link, $content] = $this->createMenu($em);
        $tree = $this->call('menu_list')['menus'][0];
        self::assertSame('main_menu', $tree['key']);
        self::assertSame([0, 1], array_column($tree['items'], 'position'));
        self::assertSame($child->getId(), $tree['items'][0]['children'][0]['id']);
        self::assertSame(0, $tree['items'][0]['children'][0]['position']);
        self::assertSame(['type' => 'content', 'id' => $content->getId()], $tree['items'][0]['children'][0]['target']);
        $pages = array_column($this->call('content_list')['items'], null, 'id');
        self::assertTrue($pages[$content->getId()]['inMenu']);

        $changed = $this->call('menu_update', ['key' => 'main_menu', 'ops' => [
            ['op' => 'rename', 'id' => $group->getId(), 'label' => 'Informationen'],
            ['op' => 'move', 'id' => $child->getId(), 'parentId' => null, 'position' => 1],
            ['op' => 'remove', 'id' => $link->getId()],
            ['op' => 'add', 'parentId' => null, 'position' => 1, 'label' => 'Buchen', 'url' => '/booking'],
            ['op' => 'add', 'parentId' => $group->getId(), 'position' => 0, 'label' => 'Seite', 'target' => ['type' => 'content', 'id' => $content->getId()]],
        ]])['menus'][0];
        self::assertSame(['Informationen', 'Buchen', 'Seite'], array_column($changed['items'], 'label'));
        self::assertSame([0, 1, 2], array_column($changed['items'], 'position'));
        self::assertSame(0, $changed['items'][0]['children'][0]['position']);
        self::assertSame('/booking', $changed['items'][1]['url']);
        self::assertSame(['type' => 'content', 'id' => $content->getId()], $changed['items'][0]['children'][0]['target']);
        $em->clear();
        self::assertSame($changed, $this->call('menu_list')['menus'][0]);
    }

    public function testMenuRejectsInvalidOperationsWithoutSaving(): void
    {
        $this->initialize(4);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        [, $group, $child] = $this->createMenu($em);
        $original = $this->call('menu_list');
        foreach ([
            [
                ['op' => 'rename', 'id' => $group->getId(), 'label' => 'Unchanged'],
                ['op' => 'remove', 'id' => 99999],
            ],
            [['op' => 'move', 'id' => $group->getId(), 'parentId' => $child->getId(), 'position' => 0]],
            [['op' => 'add', 'parentId' => $child->getId(), 'position' => 0, 'label' => 'Too deep']],
            [['op' => 'add', 'position' => 0, 'label' => 'Bad', 'target' => ['type' => 'content', 'id' => 99999]]],
            [['op' => 'add', 'position' => 0, 'label' => 'Bad', 'url' => 'javascript:alert(1)']],
        ] as $ops) {
            $this->assertToolError('menu_update', ['key' => 'main_menu', 'ops' => $ops], 'error');
            self::assertSame($original, $this->call('menu_list'));
        }
        $this->assertToolError('menu_update', ['key' => 'main_menu', 'ops' => [
            ['op' => 'rename', 'id' => $group->getId(), 'label' => 'Unchanged'],
            ['op' => 'add', 'position' => 0, 'label' => 'Bad', 'target' => ['type' => 'teamsite', 'id' => 99999]],
        ]], 'not_found');
        self::assertSame($original, $this->call('menu_list'));
    }

    public function testMenuPreservesAndAddsTeamsiteAndNewsTargets(): void
    {
        $this->initialize(4);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        [$menu] = $this->createMenu($em);
        $teamsite = (new Teamsite())->setTitle('Team')->setDescription('Beschreibung');
        $teamsite->setAuthorId(Uuid::fromInteger('4'));
        $teamsite->setModifierId(Uuid::fromInteger('4'));
        $newTeamsite = (new Teamsite())->setTitle('Another team')->setDescription('Beschreibung');
        $newTeamsite->setAuthorId(Uuid::fromInteger('4'));
        $newTeamsite->setModifierId(Uuid::fromInteger('4'));
        $news = (new News())->setTitle('News')->setContent('Text');
        $news->setAuthorId(Uuid::fromInteger('4'));
        $news->setModifierId(Uuid::fromInteger('4'));
        $menu->getNodes()->first()->setPos(1, 10);
        $menu->addNode((new NavigationNodeTeamsite($teamsite))->setName('Team')->setPos(8, 9));
        $em->persist($teamsite);
        $em->persist($newTeamsite);
        $em->persist($news);
        $em->flush();
        self::assertSame(['items' => [
            ['id' => $teamsite->getId(), 'title' => 'Team'],
            ['id' => $newTeamsite->getId(), 'title' => 'Another team'],
        ]], $this->call('teamsite_list'));
        $result = $this->call('menu_update', ['key' => 'main_menu', 'ops' => [
            ['op' => 'add', 'position' => 3, 'label' => 'News', 'target' => ['type' => 'news', 'id' => $news->getId()]],
            ['op' => 'add', 'position' => 4, 'label' => 'Another team', 'target' => ['type' => 'teamsite', 'id' => $newTeamsite->getId()]],
        ]])['menus'][0];
        self::assertSame(['type' => 'teamsite', 'id' => $teamsite->getId()], $result['items'][2]['target']);
        self::assertSame(['type' => 'news', 'id' => $news->getId()], $result['items'][3]['target']);
        self::assertSame(['type' => 'teamsite', 'id' => $newTeamsite->getId()], $result['items'][4]['target']);
        $em->clear();
        self::assertSame($result, $this->call('menu_list')['menus'][0]);
    }

    public function testMenuDatabaseFailureRollsBackEntireTree(): void
    {
        $this->initialize(4);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $connection = $em->getConnection();
        if (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('This rollback test uses a SQLite trigger.');
        }
        $this->createMenu($em);
        $before = $connection->fetchAllAssociative('SELECT * FROM navigation_node ORDER BY id');
        $connection->executeStatement("CREATE TRIGGER test_menu_failure BEFORE INSERT ON navigation_node WHEN NEW.name = 'Boom' BEGIN SELECT RAISE(FAIL, 'test failure'); END");
        try {
            $this->client->request('POST', '/mcp', [], [], $this->headers(), json_encode([
                'jsonrpc' => '2.0',
                'id' => 5,
                'method' => 'tools/call',
                'params' => ['name' => 'menu_update', 'arguments' => [
                    'key' => 'main_menu',
                    'ops' => [['op' => 'add', 'position' => 0, 'label' => 'Boom']],
                ]],
            ], JSON_THROW_ON_ERROR));
            $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertArrayHasKey('error', $response);
            self::assertSame(0, $connection->getTransactionNestingLevel());
            self::assertSame($before, $connection->fetchAllAssociative('SELECT * FROM navigation_node ORDER BY id'));
        } finally {
            $connection->executeStatement('DROP TRIGGER test_menu_failure');
        }
    }

    public function testPermissionsAndDiscovery(): void
    {
        $this->initialize(4);
        $this->client->request('POST', '/mcp', [], [], $this->headers(), json_encode([
            'jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list',
        ], JSON_THROW_ON_ERROR));
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $tools = array_column($response['result']['tools'], null, 'name');
        foreach (['menu_list', 'menu_update', 'teamsite_list', 'faq_list', 'faq_create', 'faq_update', 'faq_patch'] as $name) {
            self::assertArrayHasKey($name, $tools);
        }
        self::assertTrue($tools['menu_list']['annotations']['readOnlyHint']);
        self::assertTrue($tools['teamsite_list']['annotations']['readOnlyHint']);
        self::assertTrue($tools['faq_list']['annotations']['readOnlyHint']);
        self::assertTrue($tools['menu_update']['annotations']['destructiveHint']);

        $this->token = $this->createToken(3);
        foreach ([
            ['menu_list', []],
            ['teamsite_list', []],
            ['menu_update', ['key' => 'main_menu', 'ops' => [['op' => 'remove', 'id' => 1]]]],
            ['faq_list', []],
            ['faq_create', ['question' => 'Question?', 'answer' => 'Answer']],
            ['faq_update', ['id' => 1, 'fields' => ['question' => 'x']]],
            ['faq_patch', ['id' => 1, 'edits' => [['oldText' => 'x', 'newText' => 'y']]]],
        ] as [$tool, $arguments]) {
            $this->assertToolError($tool, $arguments, 'forbidden');
        }
    }

    private function createMenu(EntityManagerInterface $em): array
    {
        $content = (new Content())->setTitle('Seite')->setContent('<p>Inhalt</p>');
        $content->setAuthorId(Uuid::fromInteger('4'));
        $content->setModifierId(Uuid::fromInteger('4'));
        $menu = (new Navigation())->setName(NavigationService::NAV_LOCATION_MAIN)->setMaxDepth(2);
        $root = (new NavigationNodeRoot())->setName('main_menu')->setPos(1, 8);
        $group = (new NavigationNodeEmpty())->setName('Infos')->setPos(2, 5);
        $child = (new NavigationNodeContent($content))->setName('Seite')->setPos(3, 4);
        $link = (new NavigationNodeGeneric('/booking'))->setName('Buchen alt')->setPos(6, 7);
        foreach ([$root, $group, $child, $link] as $node) {
            $menu->addNode($node);
        }
        $em->persist($content);
        $em->persist($menu);
        $em->flush();

        return [$menu, $group, $child, $link, $content];
    }
}
