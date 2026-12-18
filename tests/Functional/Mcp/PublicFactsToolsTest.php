<?php

namespace App\Tests\Functional\Mcp;

use App\Entity\Booking;
use App\Entity\BookingResource;
use App\Entity\GalleryEvent;
use App\Entity\GalleryImage;
use App\Entity\ShopAddon;
use App\Entity\ShopOrder;
use App\Entity\ShopOrderPositionAddon;
use App\Entity\ShopOrderStatus;
use App\Entity\Sponsor;
use App\Entity\SponsorCategory;
use App\Entity\Tourney;
use App\Entity\TourneyRules;
use App\Entity\TourneyStage;
use App\Entity\TourneyTeam;
use App\Service\BookingService;
use App\Service\SettingService;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

class PublicFactsToolsTest extends McpTestCase
{
    public function testVisibleTournamentsAndAggregateCounts(): void
    {
        $this->initialize(7);
        $this->enable(['lan.tourney.enabled', 'lan.tourney.registration_open']);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $visible = $this->tournament('Chess', false)->setMaxTeams(2)
            ->setDescription('<p>Start um 18 Uhr; Preis: Pokal.</p>')
            ->setRulesFileName('chess-rules.pdf')->setGroupCount(2)->setGroupAdvance(1);
        $visible->addTeam((new TourneyTeam())->setName('Private Team Name'));
        $visible->addTeam((new TourneyTeam())->setName('Other Team'));
        $hidden = $this->tournament('Hidden tournament', true);
        $em->persist($visible);
        $em->persist($hidden);
        $em->flush();

        $result = $this->call('tournament_list', ['limit' => 1]);
        self::assertTrue($result['featureEnabled']);
        self::assertSame(1, $result['total']);
        self::assertSame('Chess', $result['items'][0]['name']);
        self::assertSame('Double Elimination', $result['items'][0]['mode']);
        self::assertSame('<p>Start um 18 Uhr; Preis: Pokal.</p>', $result['items'][0]['description']);
        self::assertStringEndsWith('/uploads/tourney-rules/chess-rules.pdf', $result['items'][0]['rulesUrl']);
        self::assertSame(1, $result['items'][0]['tokenCost']);
        self::assertSame(2, $result['items'][0]['groupCount']);
        self::assertSame(1, $result['items'][0]['groupAdvance']);
        self::assertSame(2, $result['items'][0]['teamCount']);
        self::assertSame(0, $result['items'][0]['teamSlotsRemaining']);
        self::assertTrue($result['items'][0]['registrationOpen']);
        self::assertArrayNotHasKey('startTime', $result['items'][0]);
        self::assertArrayNotHasKey('prizes', $result['items'][0]);
        self::assertStringNotContainsString('Private Team Name', json_encode($result, JSON_THROW_ON_ERROR));
        self::assertSame([], $this->call('tournament_list', ['limit' => 1, 'offset' => 1])['items']);
        static::getContainer()->get(SettingService::class)->set('lan.tourney.registration_open', '0');
        self::assertFalse($this->call('tournament_list')['items'][0]['registrationOpen']);
        $em->find(Tourney::class, $visible->getId())->setRulesFileName(null);
        $em->flush();
        self::assertNull($this->call('tournament_list')['items'][0]['rulesUrl']);
    }

    public function testBookingSlotsMatchServiceAcrossDayBoundaries(): void
    {
        $this->initialize(7);
        $this->enable(['booking.enabled']);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $from = (new \DateTimeImmutable('+2 days'))->setTime(0, 0);
        $resourceEnd = $from->modify('+2 days');
        $to = $from->modify('+40 days');
        $resource = (new BookingResource())
            ->setName('Dusche')->setDescription('Halle 17')->setUnitCount(2)->setSlotDurationMinutes(30)
            ->setBufferMinutes(5)->setMaxBookingsPerUser(2)
            ->setAvailableFrom($from->modify('+23 hours 50 minutes'))->setAvailableUntil($resourceEnd);
        $inactive = (new BookingResource())
            ->setName('Intern')->setActive(false)->setAvailableFrom($from)->setAvailableUntil($to);
        $em->persist($resource);
        $em->persist($inactive);
        $em->flush();
        $start = $resource->getAvailableFrom();
        $booking = (new Booking())->setResource($resource)->setUserUuid(Uuid::fromInteger('123456'))
            ->setUnitNumber(1)->setStartAt($start)->setEndAt($start->modify('+30 minutes'));
        $cancelled = (new Booking())->setResource($resource)->setUserUuid(Uuid::fromInteger('123457'))
            ->setUnitNumber(2)->setStartAt($start)->setEndAt($start->modify('+30 minutes'))->setCancelledAt(new \DateTimeImmutable());
        $em->persist($booking);
        $em->persist($cancelled);
        $em->flush();

        $args = ['from' => $from->format(DATE_ATOM), 'to' => $to->format(DATE_ATOM), 'limit' => 500];
        $result = $this->call('booking_slot_list', $args);
        $expected = static::getContainer()->get(BookingService::class)->getAvailability($resource, $from, $to);
        self::assertSame(count($expected), $result['total']);
        self::assertSame(count($expected), count($result['items']));
        foreach ($expected as $index => $slot) {
            self::assertSame($slot['start']->getTimestamp(), (new \DateTimeImmutable($result['items'][$index]['start']))->getTimestamp());
            self::assertSame($slot['free'], $result['items'][$index]['free']);
        }
        self::assertSame(1, $result['items'][0]['free']);
        self::assertSame(2, $result['items'][0]['total']);
        self::assertSame('Halle 17', $result['items'][0]['resourceDescription']);
        self::assertSame(30, $result['items'][0]['slotDurationMinutes']);
        self::assertSame(5, $result['items'][0]['bufferMinutes']);
        self::assertSame(2, $result['items'][0]['maxBookingsPerUser']);
        self::assertStringEndsWith('/booking/'.$resource->getId(), $result['items'][0]['resourceUrl']);
        self::assertStringNotContainsString(Uuid::fromInteger('123456')->toString(), json_encode($result, JSON_THROW_ON_ERROR));
        $page = $this->call('booking_slot_list', array_merge($args, ['limit' => 1, 'offset' => 1, 'resourceId' => $resource->getId()]));
        self::assertSame([$result['items'][1]], $page['items']);
        self::assertSame($result['total'], $page['total']);
        $this->assertToolError('booking_slot_list', ['from' => 'tomorrow'], 'validation_failed');
        $this->assertToolError('booking_slot_list', ['from' => $to->format(DATE_ATOM), 'to' => $from->format(DATE_ATOM)], 'validation_failed');
        $this->assertToolError('booking_slot_list', ['resourceId' => $inactive->getId()], 'not_found');
    }

    public function testBookingSlotsAreOrderedByInstantAcrossDstFallback(): void
    {
        $this->initialize(7);
        $this->enable(['booking.enabled']);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $year = (int) date('Y') + 2;
        $day = new \DateTimeImmutable('last sunday of October '.$year, new \DateTimeZone('Europe/Vienna'));
        $utcDay = new \DateTimeImmutable($day->format('Y-m-d').'T00:00:00+00:00');
        $early = $utcDay->modify('+45 minutes');
        $late = $utcDay->modify('+75 minutes');
        foreach (['Earlier' => $early, 'Later' => $late] as $name => $start) {
            $em->persist((new BookingResource())->setName($name)->setSlotDurationMinutes(30)
                ->setAvailableFrom($start)->setAvailableUntil($start->modify('+30 minutes')));
        }
        $em->flush();
        $result = $this->call('booking_slot_list', [
            'from' => $day->format(DATE_ATOM),
            'to' => $day->modify('+1 day')->format(DATE_ATOM),
        ]);
        self::assertSame(['Earlier', 'Later'], array_column($result['items'], 'resourceName'));
        self::assertSame($early->getTimestamp(), (new \DateTimeImmutable($result['items'][0]['start']))->getTimestamp());
        self::assertSame($late->getTimestamp(), (new \DateTimeImmutable($result['items'][1]['start']))->getTimestamp());
    }

    public function testSponsorsAndGalleryUsePublicEntries(): void
    {
        $this->initialize(7);
        $this->enable(['sponsor.enabled']);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $category = (new SponsorCategory())->setName('Gold')->setPriority(1);
        $visible = (new Sponsor())->setName('ACME')->setCategory($category)->setIsVisible(true)
            ->setUrl('https://example.com')->setText('<p>Partner für Glasfaser.</p>');
        $visible->setAuthorId(Uuid::fromInteger('4'));
        $visible->setModifierId(Uuid::fromInteger('4'));
        $visible->getLogo()->setName('logo.png');
        $hidden = (new Sponsor())->setName('Hidden sponsor')->setCategory($category)->setIsVisible(false);
        $hidden->setAuthorId(Uuid::fromInteger('4'));
        $hidden->setModifierId(Uuid::fromInteger('4'));
        $event = (new GalleryEvent())->setName('LAN')->setPriority(1);
        $empty = (new GalleryEvent())->setName('Empty')->setPriority(2);
        $image = (new GalleryImage())->setGalleryEvent($event);
        $image->setImageName('a.jpg');
        $orphan = new GalleryImage();
        $orphan->setImageName('b.jpg');
        foreach ([$category, $visible, $hidden, $event, $empty, $image, $orphan] as $entity) {
            $em->persist($entity);
        }
        $em->flush();

        $sponsors = $this->call('sponsor_list');
        self::assertSame(1, $sponsors['total']);
        self::assertSame('ACME', $sponsors['items'][0]['name']);
        self::assertSame('<p>Partner für Glasfaser.</p>', $sponsors['items'][0]['description']);
        self::assertSame('Gold', $sponsors['items'][0]['category']);
        self::assertStringEndsWith('/images/sponsor/logo.png', $sponsors['items'][0]['logoUrl']);
        $gallery = $this->call('gallery_list', ['limit' => 1]);
        self::assertSame(2, $gallery['total']);
        self::assertSame('LAN', $gallery['items'][0]['name']);
        self::assertSame(1, $gallery['items'][0]['priority']);
        self::assertSame(1, $gallery['items'][0]['imageCount']);
        self::assertStringEndsWith('/gallery/event/'.$event->getId(), $gallery['items'][0]['url']);
        $unassigned = $this->call('gallery_list', ['limit' => 1, 'offset' => 1])['items'][0];
        self::assertNull($unassigned['id']);
        self::assertNull($unassigned['priority']);
        self::assertSame('Ohne Event', $unassigned['name']);
        self::assertStringEndsWith('/gallery', $unassigned['url']);
    }

    public function testShopCountsOnlyCurrentOrdersAndNoPersonalData(): void
    {
        $this->initialize(7);
        $this->enable(['lan.signup.enabled']);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $limited = (new ShopAddon())->setName('Merch')->setDescription('<p>Größen S bis XL</p>')
            ->setPrice(1200)->setActive(true)->setOnlyOnce(false)->setMaxQuantityGlobal(2)->setConsumesSeats(1);
        $unlimited = (new ShopAddon())->setName('Other')->setPrice(0)->setActive(true)->setOnlyOnce(true);
        $hidden = (new ShopAddon())->setName('Hidden')->setPrice(100)->setActive(false)->setOnlyOnce(false);
        foreach ([$limited, $unlimited, $hidden] as $product) {
            $em->persist($product);
        }
        foreach ([ShopOrderStatus::Paid, ShopOrderStatus::Created, ShopOrderStatus::Canceled] as $status) {
            $order = (new ShopOrder())->setOrderer(Uuid::fromInteger('987654'))->setCreatedAt(new \DateTimeImmutable())
                ->setStatus($status)->addShopOrderPosition((new ShopOrderPositionAddon())->fillWithAddon($limited));
            $em->persist($order);
        }
        $em->flush();

        $result = $this->call('shop_product_list');
        self::assertSame(2, $result['total']);
        $items = array_column($result['items'], null, 'name');
        self::assertSame(1200, $items['Merch']['priceCents']);
        self::assertSame('<p>Größen S bis XL</p>', $items['Merch']['description']);
        self::assertSame('EUR', $items['Merch']['currency']);
        self::assertSame(0, $items['Merch']['remainingQuantity']);
        self::assertFalse($items['Merch']['available']);
        self::assertSame(2, $items['Merch']['maxQuantityGlobal']);
        self::assertSame(1, $items['Merch']['consumesSeats']);
        self::assertNull($items['Other']['remainingQuantity']);
        self::assertTrue($items['Other']['onlyOncePerUser']);
        self::assertArrayNotHasKey('sizes', $items['Other']);
        self::assertNull($items['Other']['description']);
        self::assertStringNotContainsString(Uuid::fromInteger('987654')->toString(), json_encode($result, JSON_THROW_ON_ERROR));
        self::assertCount(1, $this->call('shop_product_list', ['limit' => 1, 'offset' => 1])['items']);
    }

    public function testDisabledFeaturesAndToolDiscovery(): void
    {
        $this->initialize(7);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $category = (new SponsorCategory())->setName('Gold')->setPriority(1);
        $sponsor = (new Sponsor())->setName('Sponsor')->setCategory($category)->setIsVisible(true);
        $sponsor->setAuthorId(Uuid::fromInteger('4'));
        $sponsor->setModifierId(Uuid::fromInteger('4'));
        $resource = (new BookingResource())->setName('Dusche')
            ->setAvailableFrom(new \DateTimeImmutable('+1 day'))->setAvailableUntil(new \DateTimeImmutable('+2 days'));
        $product = (new ShopAddon())->setName('Product')->setPrice(100)->setActive(true)->setOnlyOnce(false);
        foreach ([$this->tournament('Visible', false), $category, $sponsor, $resource, $product] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        foreach (['tournament_list', 'booking_slot_list', 'sponsor_list', 'shop_product_list'] as $name) {
            $result = $this->call($name);
            self::assertFalse($result['featureEnabled']);
            self::assertSame([], $result['items']);
            self::assertSame(0, $result['total']);
        }
        $this->client->request('POST', '/mcp', [], [], $this->headers(), json_encode([
            'jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list',
        ], JSON_THROW_ON_ERROR));
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $tools = array_column($response['result']['tools'], null, 'name');
        foreach (['tournament_list', 'booking_slot_list', 'sponsor_list', 'gallery_list', 'shop_product_list'] as $name) {
            self::assertTrue($tools[$name]['annotations']['readOnlyHint']);
        }
    }

    private function enable(array $keys): void
    {
        $settings = static::getContainer()->get(SettingService::class);
        foreach ($keys as $key) {
            self::assertTrue($settings->set($key, '1'));
        }
    }

    private function tournament(string $name, bool $hidden): Tourney
    {
        $tourney = (new Tourney())->setName($name)->setDescription('')->setHidden($hidden)
            ->setStatus(TourneyStage::Registration)->setToken(1)->setTeamsize(2)->setMode(TourneyRules::DoubleElimination);
        $tourney->setAuthorId(Uuid::fromInteger('4'));
        $tourney->setModifierId(Uuid::fromInteger('4'));

        return $tourney;
    }
}
