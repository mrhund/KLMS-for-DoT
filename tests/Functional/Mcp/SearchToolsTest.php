<?php

namespace App\Tests\Functional\Mcp;

use App\Entity\Content;
use App\Entity\Faq;
use App\Entity\News;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

class SearchToolsTest extends McpTestCase
{
    public function testSearchFindsVisibleTextAcrossSources(): void
    {
        $this->initialize(7);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $content = (new Content())->setTitle('LAN Infos')->setContent(
            '<p>Parkplätze&nbsp;gratis</p><p>Duschen &amp; mehr</p><script>Geheimwort</script><style>Stilwort</style><span hidden>Verstecktwort</span><a title="Attributwort">Link</a>'
        );
        $content->setAuthorId(Uuid::fromInteger('7'));
        $content->setModifierId(Uuid::fromInteger('7'));
        $faq = (new Faq())->setQuestion('Wo sind die Duschen?')->setAnswer('<p>Parkplätze gratis</p>');
        $inactiveFaq = (new Faq())->setQuestion('Duschen')->setAnswer('Parkplätze')->setActive(false);
        $news = (new News())->setTitle('Duschen')->setContent('<p>Parkplätze vorhanden</p>');
        $future = (new News())->setTitle('Duschen')->setContent('Parkplätze')->setPublishedFrom(new \DateTime('+1 day'));
        $expired = (new News())->setTitle('Duschen')->setContent('Parkplätze')->setPublishedTo(new \DateTime('-1 day'));
        foreach ([$news, $future, $expired] as $entry) {
            $entry->setAuthorId(Uuid::fromInteger('7'));
            $entry->setModifierId(Uuid::fromInteger('7'));
        }
        foreach ([$content, $faq, $inactiveFaq, $news, $future, $expired] as $entry) {
            $em->persist($entry);
        }
        $em->flush();

        $result = $this->call('search', ['query' => 'DUSCHEN parkplätze']);
        self::assertSame(3, $result['total']);
        self::assertSame(['faq', 'news', 'content'], array_column($result['items'], 'type'));
        self::assertSame($faq->getId(), $result['items'][0]['id']);
        self::assertStringEndsWith('/faq', $result['items'][0]['publicUrl']);
        self::assertSame($news->getId(), $result['items'][1]['id']);
        self::assertStringEndsWith('/news/'.$news->getId(), $result['items'][1]['publicUrl']);
        self::assertSame($content->getId(), $result['items'][2]['id']);
        self::assertStringEndsWith('/content/'.$content->getId(), $result['items'][2]['publicUrl']);
        self::assertSame('Parkplätze gratis Duschen & mehr Link', $result['items'][2]['snippet']);
        self::assertSame(2, $result['items'][2]['matches']);
        foreach (['Geheimwort', 'Stilwort', 'Verstecktwort', 'Attributwort'] as $hidden) {
            self::assertSame(0, $this->call('search', ['query' => $hidden])['total']);
        }
        self::assertSame(0, $this->call('search', ['query' => 'Duschen nonexistent'])['total']);
        $filtered = $this->call('search', ['query' => 'Duschen', 'types' => ['news']]);
        self::assertSame([$result['items'][1]['id']], array_column($filtered['items'], 'id'));
        self::assertSame(1, $filtered['total']);
        $limited = $this->call('search', ['query' => 'Duschen', 'limit' => 1]);
        self::assertSame(3, $limited['total']);
        self::assertCount(1, $limited['items']);
    }

    public function testSearchValidationSnippetsAndDiscovery(): void
    {
        $this->initialize(7);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $faq = (new Faq())->setQuestion('Lange Antwort')
            ->setAnswer(str_repeat('vorher ', 20).'Stichwort '.str_repeat('nachher ', 20));
        $em->persist($faq);
        $em->flush();
        $result = $this->call('search', ['query' => 'Stichwort']);
        $snippet = $result['items'][0]['snippet'];
        self::assertLessThanOrEqual(150, mb_strlen($snippet));
        self::assertStringStartsWith('…', $snippet);
        self::assertStringEndsWith('…', $snippet);
        self::assertStringContainsString('Stichwort', $snippet);
        $longWord = str_repeat('ä', 100);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $faq = $em->find(Faq::class, $faq->getId());
        $faq->setAnswer(str_repeat('vorher ', 20).$longWord.str_repeat(' nachher', 20));
        $em->flush();
        $longSnippet = $this->call('search', ['query' => $longWord])['items'][0]['snippet'];
        self::assertLessThanOrEqual(150, mb_strlen($longSnippet));
        self::assertStringContainsString($longWord, $longSnippet);
        foreach ([' ', 'x', 'a b', str_repeat('x', 101)] as $query) {
            $this->assertToolError('search', ['query' => $query], 'validation_failed');
        }
        $this->client->request('POST', '/mcp', [], [], $this->headers(), json_encode([
            'jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list',
        ], JSON_THROW_ON_ERROR));
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $tools = array_column($response['result']['tools'], null, 'name');
        self::assertTrue($tools['search']['annotations']['readOnlyHint']);
    }

    public function testSearchRanksTitleMatchesAndMoreRecentNews(): void
    {
        $this->initialize(7);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $bodyMatch = (new News())->setTitle('Andere')->setContent('Duschen Duschen Duschen');
        $older = (new News())->setTitle('Duschen')->setContent('Text')->setPublishedFrom(new \DateTime('-2 days'));
        $newer = (new News())->setTitle('Duschen')->setContent('Text')->setPublishedFrom(new \DateTime('-1 day'));
        foreach ([$bodyMatch, $older, $newer] as $news) {
            $news->setAuthorId(Uuid::fromInteger('7'));
            $news->setModifierId(Uuid::fromInteger('7'));
            $em->persist($news);
        }
        $em->flush();
        $result = $this->call('search', ['query' => 'Duschen', 'types' => ['news']]);
        self::assertSame([$newer->getId(), $older->getId(), $bodyMatch->getId()], array_column($result['items'], 'id'));
        self::assertSame([1, 1, 3], array_column($result['items'], 'matches'));
    }

    public function testSearchRanksWordBoundariesAheadOfInternalMatches(): void
    {
        $this->initialize(7);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $whole = (new Faq())->setQuestion('Event')->setAnswer('Die LAN beginnt.');
        $prefix = (new Faq())->setQuestion('Landkarte')->setAnswer('Anfahrt');
        $inside = (new Faq())->setQuestion('Clan')->setAnswer('Clan Plan '.str_repeat('Clan ', 20));
        $compound = (new Faq())->setQuestion('Duschen')->setAnswer('Einzelduschen vorhanden.');
        foreach ([$whole, $prefix, $inside, $compound] as $faq) {
            $em->persist($faq);
        }
        $em->flush();
        $result = $this->call('search', ['query' => 'LAN', 'types' => ['faq']]);
        self::assertSame([$whole->getId(), $prefix->getId(), $inside->getId()], array_column($result['items'], 'id'));
        self::assertSame([1, 1, 1], array_column($result['items'], 'matches'));
        $result = $this->call('search', ['query' => 'duschen', 'types' => ['faq']]);
        self::assertSame($compound->getId(), $result['items'][0]['id']);
        self::assertStringContainsString('Einzelduschen', $result['items'][0]['snippet']);
    }

    public function testSearchAnchorsSnippetsAtPhraseOrLongestWord(): void
    {
        $this->initialize(7);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $phrase = (new Faq())->setQuestion('Anfahrt')->setAnswer(
            str_repeat('beim Einlass ', 25).'Ried im Innkreis '.str_repeat('danach ', 25)
        );
        $longest = (new Faq())->setQuestion('Hausordnung')->setAnswer(
            'Ried '.str_repeat('beim Einlass ', 25).'Innkreis '.str_repeat('danach ', 25)
        );
        $em->persist($phrase);
        $em->persist($longest);
        $em->flush();
        $items = array_column($this->call('search', ['query' => 'Ried im Innkreis'])['items'], null, 'id');
        self::assertStringContainsString('Ried im Innkreis', $items[$phrase->getId()]['snippet']);
        self::assertStringContainsString('Innkreis', $items[$longest->getId()]['snippet']);
        self::assertSame(3, $items[$phrase->getId()]['matches']);
        self::assertSame(3, $items[$longest->getId()]['matches']);
    }

    public function testSearchRejectsInvalidSchemaArguments(): void
    {
        $this->initialize(7);
        $result = $this->requestTool('search', ['query' => 'Duschen', 'types' => []]);
        self::assertTrue($result['isError'] ?? false);
        $error = json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('validation_failed', $error['error']['code']);
        self::assertSame(['types'], $error['error']['details']['fields']);
        foreach ([
            ['query' => 'Duschen', 'types' => ['unknown']],
            ['query' => 'Duschen', 'limit' => 0],
            ['query' => 'Duschen', 'limit' => 21],
        ] as $arguments) {
            $this->client->request('POST', '/mcp', [], [], $this->headers(), json_encode([
                'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call',
                'params' => ['name' => 'search', 'arguments' => $arguments],
            ], JSON_THROW_ON_ERROR));
            $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(-32602, $response['error']['code']);
        }
    }
}
