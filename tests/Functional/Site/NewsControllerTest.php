<?php

namespace App\Tests\Functional\Site;

use App\DataFixtures\NewsFixtures;
use App\Entity\News;
use App\Form\NewsType;
use App\Service\SettingService;
use App\Tests\Functional\DatabaseWebTestCase;
use Doctrine\ORM\EntityManagerInterface;

class NewsControllerTest extends DatabaseWebTestCase
{
    public function testHtml5DatesOptionIsOptIn(): void
    {
        $formFactory = static::getContainer()->get('form.factory');

        $defaultForm = $formFactory->create(NewsType::class);
        $this->assertFalse($defaultForm->get('publishedFrom')->getConfig()->getOption('html5'));
        $this->assertFalse($defaultForm->get('publishedTo')->getConfig()->getOption('html5'));

        $html5Form = $formFactory->create(NewsType::class, null, ['html5_dates' => true]);
        $this->assertTrue($html5Form->get('publishedFrom')->getConfig()->getOption('html5'));
        $this->assertTrue($html5Form->get('publishedTo')->getConfig()->getOption('html5'));
    }

    public function testNewsLoad()
    {
        $this->databaseTool->loadFixtures([NewsFixtures::class]);

        $crawler = $this->client->request('GET', '/');
        $this->assertResponseStatusCodeSame(200);
        $this->assertEquals(1, $this->mock->countRequests());
        $this->assertEquals(0, $this->mock->getInvalidCalls());

        $div_news = $crawler->filter('#news');
        $this->assertEquals(6, $div_news->children()->count());

        $crawler = $this->client->request('GET', '/?cnt=8');
        $this->assertResponseStatusCodeSame(200);
        $div_news = $crawler->filter('#news');
        $this->assertEquals(8, $div_news->children()->count());
    }

    public function testNewsContent()
    {
        $this->databaseTool->loadFixtures([NewsFixtures::class]);

        $crawler = $this->client->request('GET', '/?cnt=1');
        $this->assertEquals(1, $this->mock->countRequests());
        $this->assertEquals(0, $this->mock->getInvalidCalls());

        $this->assertResponseStatusCodeSame(200);
        $div_news = $crawler->filter('#news')->eq(0);
        $this->assertEquals('lorem ipsum', $div_news->filter('h2 a')->text());
        $this->assertStringStartsWith('/news/', $div_news->filter('h2 a')->attr('href'));
        $this->assertStringContainsString('gepostet von User 2', $div_news->text());
        $this->assertStringContainsString('mehr', $div_news->text());
        $this->assertNotEmpty($div_news->filter('p'));
        $this->assertGreaterThan(10, strlen($div_news->filter('p')->eq(0)->text()));
    }

    public function testNewsPagesRenderSeoMetadata(): void
    {
        $this->databaseTool->loadFixtures([NewsFixtures::class]);

        $settings = static::getContainer()->get(SettingService::class);
        $this->assertTrue($settings->set('site.about', 'Allgemeine Beschreibung'));
        $this->assertTrue($settings->set('site.title', 'Unsere LAN'));

        $crawler = $this->client->request('GET', '/news');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame('Allgemeine Beschreibung', $crawler->filter('meta[name="description"]')->attr('content'));

        $this->assertTrue($settings->set('site.news.meta_description', 'Nachrichten unserer LAN'));
        $crawler = $this->client->request('GET', '/news');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame('Nachrichten unserer LAN', $crawler->filter('meta[name="description"]')->attr('content'));
        $this->assertSame('Nachrichten unserer LAN', $crawler->filter('meta[property="og:description"]')->attr('content'));
        $this->assertSame('Nachrichten unserer LAN', $crawler->filter('meta[name="twitter:description"]')->attr('content'));
        $this->assertSame('website', $crawler->filter('meta[property="og:type"]')->attr('content'));
        $this->assertSame('/', parse_url($crawler->filter('link[rel="canonical"]')->attr('href'), PHP_URL_PATH));

        $crawler = $this->client->request('GET', '/?cnt=8');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame('Allgemeine Beschreibung', $crawler->filter('meta[name="description"]')->attr('content'));
        $this->assertSame('Allgemeine Beschreibung', $crawler->filter('meta[property="og:description"]')->attr('content'));
        $this->assertSame('Allgemeine Beschreibung', $crawler->filter('meta[name="twitter:description"]')->attr('content'));
        $this->assertSame('Unsere LAN', $crawler->filter('meta[property="og:title"]')->attr('content'));
        $this->assertSame('Unsere LAN', $crawler->filter('meta[name="twitter:title"]')->attr('content'));
        $this->assertSame('http://localhost/', $crawler->filter('link[rel="canonical"]')->attr('href'));
        $this->assertSame('http://localhost/', $crawler->filter('meta[property="og:url"]')->attr('content'));

        $this->assertTrue($settings->set('site.news.meta_description', ''));
        $crawler = $this->client->request('GET', '/news');
        $this->assertSame('Allgemeine Beschreibung', $crawler->filter('meta[name="description"]')->attr('content'));

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $news = $entityManager->getRepository(News::class)->findOneBy(['title' => 'Schnitzel']);
        $this->assertNotNull($news);
        $news->setContent('<p><strong>Erster Absatz</strong> &amp; Vorschau.</p><p>Zweiter Absatz.</p>');
        $entityManager->flush();

        $crawler = $this->client->request('GET', '/news/'.$news->getId());
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame(trim($crawler->filter('title')->text()), $crawler->filter('meta[property="og:title"]')->attr('content'));
        $this->assertSame('Erster Absatz & Vorschau.', $crawler->filter('meta[name="description"]')->attr('content'));
        $this->assertSame('article', $crawler->filter('meta[property="og:type"]')->attr('content'));
        $this->assertSame('/news/'.$news->getId(), parse_url($crawler->filter('link[rel="canonical"]')->attr('href'), PHP_URL_PATH));
    }
}