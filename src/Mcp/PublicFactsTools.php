<?php

namespace App\Mcp;

use App\Entity\BookingResource;
use App\Entity\GalleryEvent;
use App\Entity\GalleryImage;
use App\Entity\ShopAddon;
use App\Entity\Sponsor;
use App\Entity\Tourney;
use App\Entity\TourneyTeam;
use App\Service\BookingService;
use App\Service\SettingService;
use App\Service\ShopService;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\UrlHelper;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Vich\UploaderBundle\Templating\Helper\UploaderHelper;

final class PublicFactsTools extends AbstractFormTool
{
    public function __construct(
        FormFactoryInterface $forms,
        Security $security,
        UrlGeneratorInterface $router,
        private readonly EntityManagerInterface $em,
        TranslatorInterface $translator,
        private readonly SettingService $settings,
        private readonly BookingService $bookings,
        private readonly ShopService $shop,
        private readonly UploaderHelper $uploader,
        private readonly UrlHelper $urlHelper,
    ) {
        parent::__construct($forms, $security, $router, $em, $translator);
    }

    #[McpTool(name: 'tournament_list', description: 'List visible tournaments, their HTML descriptions, rules PDF URLs and aggregate team counts. Registration status does not establish an individual user’s eligibility.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function tournaments(#[Schema(minimum: 1)] int $limit = 50, #[Schema(minimum: 0)] int $offset = 0): array
    {
        $this->requireRole('ROLE_ADMIN', true);
        $enabled = (bool) $this->settings->get('lan.tourney.enabled', false);
        if (!$enabled) {
            return $this->page([], 0, $limit, $offset) + ['featureEnabled' => false];
        }
        $repo = $this->em->getRepository(Tourney::class);
        $tourneys = $repo->findBy(['hidden' => false], ['order' => 'ASC', 'id' => 'ASC'], $limit, $offset);
        $counts = [];
        if ($tourneys) {
            $rows = $this->em->createQueryBuilder()
                ->select('IDENTITY(team.tourney) AS tournamentId, COUNT(team.id) AS teamCount')
                ->from(TourneyTeam::class, 'team')
                ->where('team.tourney IN (:tourneys)')
                ->setParameter('tourneys', $tourneys)
                ->groupBy('team.tourney')
                ->getQuery()->getArrayResult();
            $counts = array_column($rows, 'teamCount', 'tournamentId');
        }
        $registrationOpen = (bool) $this->settings->get('lan.tourney.registration_open', false);
        $items = array_map(function (Tourney $tourney) use ($counts, $registrationOpen): array {
            $count = (int) ($counts[$tourney->getId()] ?? 0);
            $max = $tourney->getMaxTeams();
            $rules = empty($tourney->getRulesFileName()) ? null : $this->uploader->asset($tourney, 'rulesFile');

            return [
                'id' => $tourney->getId(),
                'name' => $tourney->getName(),
                'description' => $tourney->getDescription(),
                'rulesUrl' => null === $rules ? null : $this->urlHelper->getAbsoluteUrl($rules),
                'mode' => $tourney->getMode()?->getMessage(),
                'teamSize' => $tourney->getTeamsize(),
                'status' => $tourney->getStatus()?->getMessage(),
                'tokenCost' => $tourney->getToken(),
                'groupCount' => $tourney->getGroupCount(),
                'groupAdvance' => $tourney->getGroupAdvance(),
                'registrationOpen' => $registrationOpen && $tourney->canRegister(),
                'teamCount' => $count,
                'maxTeams' => $max,
                'teamSlotsRemaining' => null === $max ? null : max(0, $max - $count),
                'url' => $this->router->generate('tourney_show', ['id' => $tourney->getId()], UrlGeneratorInterface::ABSOLUTE_URL),
            ];
        }, $tourneys);

        return $this->page($items, $repo->count(['hidden' => false]), $limit, $offset) + ['featureEnabled' => true];
    }

    #[McpTool(name: 'booking_slot_list', description: 'List upcoming active resource slots, resource descriptions and aggregate capacity. from/to are ISO 8601 with offset; the default window is seven days. Individual eligibility may differ.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function bookingSlots(
        ?int $resourceId = null,
        ?string $from = null,
        ?string $to = null,
        #[Schema(minimum: 1)] int $limit = 50,
        #[Schema(minimum: 0)] int $offset = 0,
    ): array {
        $this->requireRole('ROLE_ADMIN', true);
        $now = new \DateTimeImmutable();
        $windowStart = null === $from ? $now : $this->parseDate($from, 'from');
        $windowEnd = null === $to ? $windowStart->modify('+7 days') : $this->parseDate($to, 'to');
        if ($windowEnd <= $windowStart) {
            throw $this->toolError('validation_failed', 'to must be later than from.', ['fields' => ['from', 'to']]);
        }
        $enabled = (bool) $this->settings->get('booking.enabled', false);
        $metadata = [
            'featureEnabled' => $enabled,
            'windowFrom' => $this->formatTimestamp($windowStart),
            'windowTo' => $this->formatTimestamp($windowEnd),
        ];
        if (!$enabled) {
            return $this->page([], 0, $limit, $offset) + $metadata;
        }
        $resources = $this->bookings->getActiveResources();
        if (null !== $resourceId) {
            $resources = array_values(array_filter($resources, fn (BookingResource $resource) => $resource->getId() === $resourceId));
            if (!$resources) {
                throw $this->toolError('not_found', 'Active booking resource not found.');
            }
        }

        $items = [];
        $total = 0;
        foreach ($this->bookingChunks($resources, $windowStart, $windowEnd, $now) as $chunk) {
            foreach ($chunk as $item) {
                if ($total >= $offset && count($items) < $limit) {
                    $items[] = $item;
                }
                ++$total;
            }
        }

        return $this->page($items, $total, $limit, $offset) + $metadata;
    }

    #[McpTool(name: 'sponsor_list', description: 'List visible sponsors, their HTML descriptions, categories, websites, and logo URLs.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function sponsors(#[Schema(minimum: 1)] int $limit = 50, #[Schema(minimum: 0)] int $offset = 0): array
    {
        $this->requireRole('ROLE_ADMIN', true);
        $enabled = (bool) $this->settings->get('sponsor.enabled', false);
        if (!$enabled) {
            return $this->page([], 0, $limit, $offset) + ['featureEnabled' => false];
        }
        $repo = $this->em->getRepository(Sponsor::class);
        $sponsors = $repo->findBy(['isVisible' => true], ['sortOrder' => 'ASC', 'name' => 'ASC', 'id' => 'ASC'], $limit, $offset);
        $items = array_map(function (Sponsor $sponsor): array {
            $logo = $this->uploader->asset($sponsor, 'logoFile');

            return [
                'id' => $sponsor->getId(),
                'name' => $sponsor->getName(),
                'description' => $sponsor->getText(),
                'website' => $sponsor->getUrl(),
                'logoUrl' => null === $logo ? null : $this->urlHelper->getAbsoluteUrl($logo),
                'category' => $sponsor->getCategory()?->getName(),
            ];
        }, $sponsors);

        return $this->page($items, $repo->count(['isVisible' => true]), $limit, $offset) + ['featureEnabled' => true];
    }

    #[McpTool(name: 'gallery_list', description: 'List public gallery events with image counts and URLs. Images without an event link to the gallery overview.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function galleries(#[Schema(minimum: 1)] int $limit = 50, #[Schema(minimum: 0)] int $offset = 0): array
    {
        $this->requireRole('ROLE_ADMIN', true);
        $rows = $this->em->createQueryBuilder()
            ->select('event.id AS id, event.name AS name, event.priority AS priority, COUNT(image.uuid) AS imageCount')
            ->from(GalleryEvent::class, 'event')
            ->innerJoin('event.galleryImages', 'image')
            ->groupBy('event.id, event.name, event.priority')
            ->orderBy('event.priority', 'ASC')->addOrderBy('event.name', 'ASC')->addOrderBy('event.id', 'ASC')
            ->getQuery()->getArrayResult();
        $items = array_map(fn (array $row) => [
            'id' => (int) $row['id'],
            'name' => $row['name'],
            'priority' => (int) $row['priority'],
            'imageCount' => (int) $row['imageCount'],
            'url' => $this->router->generate('gallery_event', ['id' => $row['id']], UrlGeneratorInterface::ABSOLUTE_URL),
        ], $rows);
        $unassigned = $this->em->getRepository(GalleryImage::class)->count(['galleryEvent' => null]);
        if ($unassigned > 0) {
            $items[] = [
                'id' => null,
                'name' => 'Ohne Event',
                'priority' => null,
                'imageCount' => $unassigned,
                'url' => $this->router->generate('gallery', [], UrlGeneratorInterface::ABSOLUTE_URL),
            ];
        }

        return $this->page(array_slice($items, $offset, $limit), count($items), $limit, $offset);
    }

    #[McpTool(name: 'shop_product_list', description: 'List active shop add-ons with HTML descriptions, prices in EUR cents and global remaining quantities. User-specific purchasing restrictions may apply.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function products(#[Schema(minimum: 1)] int $limit = 50, #[Schema(minimum: 0)] int $offset = 0): array
    {
        $this->requireRole('ROLE_ADMIN', true);
        $enabled = (bool) $this->settings->get('lan.signup.enabled', false);
        if (!$enabled) {
            return $this->page([], 0, $limit, $offset) + ['featureEnabled' => false];
        }
        $repo = $this->em->getRepository(ShopAddon::class);
        $products = $repo->findBy(['active' => true], ['sortIndex' => 'ASC', 'id' => 'ASC'], $limit, $offset);
        $ordered = $this->shop->countOrderedAddons();
        $items = array_map(function (ShopAddon $product) use ($ordered): array {
            $max = $product->getMaxQuantityGlobal();
            $remaining = null === $max ? null : max(0, $max - (int) ($ordered[$product->getId()] ?? 0));

            return [
                'id' => $product->getId(),
                'name' => $product->getName(),
                'description' => $product->getDescription(),
                'priceCents' => $product->getPrice(),
                'currency' => 'EUR',
                'available' => null === $remaining || $remaining > 0,
                'remainingQuantity' => $remaining,
                'maxQuantityGlobal' => $max,
                'onlyOncePerUser' => $product->getOnlyOnce(),
                'consumesSeats' => $product->getConsumesSeats(),
                'url' => $this->router->generate('shop_checkout', [], UrlGeneratorInterface::ABSOLUTE_URL),
            ];
        }, $products);

        return $this->page($items, $repo->count(['active' => true]), $limit, $offset) + ['featureEnabled' => true];
    }

    private function page(array $items, int $total, int $limit, int $offset): array
    {
        return ['items' => $items, 'total' => $total, 'limit' => $limit, 'offset' => $offset];
    }

    private function parseDate(string $value, string $field): \DateTimeImmutable
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:\d{2})$/D', $value)) {
            throw $this->toolError('validation_failed', $field.' must be an ISO 8601 date with an offset.', ['fields' => [$field]]);
        }
        try {
            $date = new \DateTimeImmutable($value);
        } catch (\DateMalformedStringException) {
            throw $this->toolError('validation_failed', 'Invalid '.$field.'.', ['fields' => [$field]]);
        }
        $errors = \DateTimeImmutable::getLastErrors();
        if (false !== $errors && ($errors['warning_count'] || $errors['error_count'])) {
            throw $this->toolError('validation_failed', 'Invalid '.$field.'.', ['fields' => [$field]]);
        }

        return $date;
    }

    private function bookingChunks(array $resources, \DateTimeImmutable $from, \DateTimeImmutable $to, \DateTimeImmutable $now): \Generator
    {
        $resources = array_values(array_filter($resources, fn (BookingResource $resource) =>
            $resource->getAvailableUntil() > $from && $resource->getAvailableUntil() > $now && $resource->getAvailableFrom() < $to
        ));
        if (!$resources) {
            return;
        }
        $first = min(array_map(fn (BookingResource $resource) => $resource->getAvailableFrom(), $resources));
        $last = max(array_map(fn (BookingResource $resource) => $resource->getAvailableUntil(), $resources));
        $start = max($from, $now, $first);
        $end = min($to, $last);
        while ($start < $end) {
            $next = min($start->add(new \DateInterval('P1D')), $end);
            $chunk = [];
            foreach ($resources as $resource) {
                if ($resource->getAvailableUntil() <= $start || $resource->getAvailableFrom() >= $next) {
                    continue;
                }
                $extendedEnd = min($to, $next->modify('+'.$resource->getSlotDurationMinutes().' minutes'));
                foreach ($this->bookings->getAvailability($resource, $start, $extendedEnd, $now) as $slot) {
                    if ($slot['start'] >= $next) {
                        continue;
                    }
                    $chunk[] = [
                        'resourceId' => $resource->getId(),
                        'resourceName' => $resource->getName(),
                        'resourceDescription' => $resource->getDescription(),
                        'resourceUrl' => $this->router->generate('booking_resource', ['id' => $resource->getId()], UrlGeneratorInterface::ABSOLUTE_URL),
                        'slotDurationMinutes' => $resource->getSlotDurationMinutes(),
                        'bufferMinutes' => $resource->getBufferMinutes(),
                        'maxBookingsPerUser' => $resource->getMaxBookingsPerUser(),
                        'start' => $this->formatTimestamp($slot['start']),
                        'end' => $this->formatTimestamp($slot['end']),
                        'total' => $slot['total'],
                        'free' => $slot['free'],
                        '_startTimestamp' => $slot['start']->getTimestamp(),
                    ];
                }
            }
            usort($chunk, fn (array $a, array $b) => $a['_startTimestamp'] <=> $b['_startTimestamp'] ?: $a['resourceId'] <=> $b['resourceId']);
            foreach ($chunk as &$item) {
                unset($item['_startTimestamp']);
            }
            unset($item);
            yield $chunk;
            $start = $next;
        }
    }
}
