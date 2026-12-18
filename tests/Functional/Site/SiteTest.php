<?php

namespace App\Tests\Functional\Site;

use App\DataFixtures\NavigationFixture;
use App\DataFixtures\SettingsFixture;
use App\Entity\GalleryEvent;
use App\Entity\GalleryImage;
use App\Service\SettingService;
use App\Tests\Functional\DatabaseWebTestCase;
use Doctrine\ORM\EntityManagerInterface;

class SiteTest extends DatabaseWebTestCase
{
    public function testAdminDashboardKeepsNavigationAndShowsStatistics(): void
    {
        $this->databaseTool->loadFixtures([SettingsFixture::class]);
        $this->login('admin@localhost.local');

        $this->client->request('GET', '/admin/');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('a.card[href="/admin/news"]');
        $this->assertSelectorTextContains('body', 'Gesamtbenutzer');
        $this->assertSelectorTextContains('body', 'Ausstehende Bestellungen');
    }

    public function testHomepageLoad()
    {
        $this->databaseTool->loadFixtures([]);
        $this->client->request('GET', '/');
        $this->assertResponseStatusCodeSame(200);
        $this->assertEquals(0, $this->mock->getInvalidCalls());
    }

    public function testDoTLanLayoutAndCommunityNavigation(): void
    {
        $this->databaseTool->loadFixtures([]);
        $this->client->request('GET', '/');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('#main-nav.fixed-top');
        $this->assertSelectorExists('.videobox video source[src$="/media/dot25-video-hero.mp4"]');
        $this->assertSelectorExists('#footer');
        $this->assertSelectorNotExists('#dropdownMenuCommunity');

        self::getContainer()->get(SettingService::class)->set('community.enabled', '1');
        $this->login('user2@localhost.local');
        $this->assertSelectorNotExists('#dropdownMenuCommunity');
        $this->assertSelectorExists('#dropdownMenuCommunityMobile');

        self::getContainer()->get(SettingService::class)->set('community.enabled', '0');
        $this->client->request('GET', '/');
        $this->assertSelectorNotExists('#dropdownMenuCommunity');
        $this->assertSelectorNotExists('#dropdownMenuCommunityMobile');
    }

    public function testHomepageTitle()
    {
        $this->databaseTool->loadFixtures([SettingsFixture::class]);
        $crawler = $this->client->request('GET', '/');
        $this->assertResponseStatusCodeSame(200);
        $meta_description = $crawler->filter('title')->eq(0)->text();
        $this->assertEquals('KRRU Lan Management System - News', $meta_description);
        $this->assertEquals(0, $this->mock->getInvalidCalls());
    }

    public function testGalleryTextSettingIsRendered(): void
    {
        $this->databaseTool->loadFixtures([SettingsFixture::class]);
        self::getContainer()->get(SettingService::class)->set('lan.gallery.text', '<strong>Galerie-Konfiguration funktioniert</strong>');

        $this->client->request('GET', '/gallery');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('#main', 'Galerie-Konfiguration funktioniert');
        $this->assertSelectorExists('#main strong');
    }

    public function testGalleryDisplaysAllEventsWithoutFilter(): void
    {
        $this->databaseTool->loadFixtures([]);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        foreach (['Event Eins', 'Event Zwei'] as $priority => $name) {
            $event = (new GalleryEvent())->setName($name)->setPriority($priority);
            $image = (new GalleryImage())->setGalleryEvent($event);
            $image->setImageName('bild.jpg');
            $em->persist($event);
            $em->persist($image);
        }
        $em->flush();
        $em->clear();

        $this->client->request('GET', '/gallery');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[aria-label="Event Navigation"]');
        $this->assertSelectorCount(2, '.event-section');
        $this->assertSelectorTextContains('#main', 'Event Eins');
        $this->assertSelectorTextContains('#main', 'Event Zwei');
        $this->assertSelectorCount(2, '.event-section a.glightbox');
    }

    public function testNavigation()
    {
        $this->databaseTool->loadFixtures([NavigationFixture::class]);
        $crawler = $this->client->request('GET', '/');
        $this->assertResponseStatusCodeSame(200);
        $this->assertEquals(0, $this->mock->getInvalidCalls());

        $nav = $crawler->filter('nav');
        $this->assertEquals(1, $nav->count());
        $nav_items = $nav->eq(0)->filter('#main-nav-content > ul > li:not(.nav-only-collapsed) > a, #main-nav-content > ul > li:not(.nav-only-collapsed) > ul > li > a');
        $this->assertEquals(12, $nav_items->count());
        $this->assertEquals('Home', $nav_items->eq(0)->text());
        $this->assertEquals('Lan Party', $nav_items->eq(1)->text());
        $this->assertEquals('Facts', $nav_items->eq(2)->text());
        $this->assertEquals('FAQ', $nav_items->eq(5)->text());
        $this->assertEquals('Team', $nav_items->eq(7)->text());

        $bottom_nav = $crawler->filter('#bottom-nav');
        $this->assertEquals(1, $bottom_nav->count());
        $nav_items = $bottom_nav->eq(0)->filter('a');
        $this->assertEquals(3, $nav_items->count());
        $this->assertEquals('AGB', $nav_items->eq(0)->text());
        $this->assertEquals('Impressum', $nav_items->eq(1)->text());
        $this->assertEquals('Datenschutz', $nav_items->eq(2)->text());
    }

    public function testSocialMediaLinks() {
        $this->databaseTool->loadFixtures([SettingsFixture::class]);
        $crawler = $this->client->request('GET', '/');
        $this->assertEquals(0, $this->mock->getInvalidCalls());

        $this->assertResponseStatusCodeSame(200);
        $button_group = $crawler->filter('.social-btn-group');
        $this->assertEquals(1, $button_group->count());
        $buttons = $button_group->filter('a');
        $this->assertEquals(2, $buttons->count());
        $this->assertNotEmpty($button_group->filter('a[title=Steam]'));
        $this->assertNotEmpty($button_group->filter('a[title=Discord]'));
        $this->assertEmpty($button_group->filter('a[title=Facebook]'));
    }
}