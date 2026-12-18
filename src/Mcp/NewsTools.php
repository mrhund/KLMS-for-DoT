<?php

namespace App\Mcp;

use App\Entity\News;
use App\Form\NewsType;
use App\Repository\NewsRepository;
use App\Service\NewsService;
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

final class NewsTools extends AbstractFormTool
{
    public function __construct(
        FormFactoryInterface $forms,
        Security $security,
        UrlGeneratorInterface $router,
        EntityManagerInterface $entityManager,
        TranslatorInterface $translator,
        private readonly NewsService $service,
        private readonly NewsRepository $repository,
        private readonly UploaderHelper $uploader,
        private readonly UrlHelper $urlHelper,
    ) {
        parent::__construct($forms, $security, $router, $entityManager, $translator);
    }

    #[McpTool(name: 'news_list', description: 'List news without HTML. activeOnly selects currently visible news; query searches titles. publishedAfter and publishedBefore are inclusive ISO 8601 timestamps with offset; news visibility must overlap the specified interval. For publishedBefore, a missing publishedFrom falls back to created; a missing publishedTo is unlimited. total counts matches before pagination.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function list(
        #[Schema(minimum: 1)] int $limit = 20,
        #[Schema(minimum: 0)] int $offset = 0,
        bool $activeOnly = false,
        ?string $query = null,
        ?string $publishedAfter = null,
        ?string $publishedBefore = null,
    ): array {
        $this->requireRole('ROLE_ADMIN_NEWS');
        $after = null === $publishedAfter ? null : $this->parseDate($publishedAfter, 'publishedAfter');
        $before = null === $publishedBefore ? null : $this->parseDate($publishedBefore, 'publishedBefore');
        if (null !== $after && null !== $before && $after > $before) {
            throw $this->toolError('validation_failed', 'publishedAfter must not be later than publishedBefore.', ['fields' => ['publishedAfter', 'publishedBefore']]);
        }
        $builder = $this->repository->createQueryBuilder('n');
        if ($activeOnly) {
            $builder->andWhere('(n.publishedFrom IS NULL OR n.publishedFrom <= :now)')
                ->andWhere('(n.publishedTo IS NULL OR n.publishedTo >= :now)')
                ->setParameter('now', new \DateTime());
        }
        if (null !== $query) {
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($query));
            $builder->andWhere("LOWER(n.title) LIKE :query ESCAPE '!'")->setParameter('query', '%'.$escaped.'%');
        }
        if (null !== $after) {
            // Stored timestamps have second precision; round a fractional lower bound up.
            if (0 !== (int) $after->format('u')) {
                $after = $after->modify('+1 second');
            }
            $builder->andWhere('(n.publishedTo IS NULL OR n.publishedTo >= :after)')
                ->setParameter('after', $after->setTimezone(new \DateTimeZone(date_default_timezone_get())));
        }
        if (null !== $before) {
            $builder->andWhere('COALESCE(n.publishedFrom, n.created) <= :before')
                ->setParameter('before', $before->setTimezone(new \DateTimeZone(date_default_timezone_get())));
        }
        $count = clone $builder;
        $total = (int) $count->select('COUNT(n.id)')->getQuery()->getSingleScalarResult();
        $items = $builder->addSelect('CASE WHEN n.publishedFrom IS NULL THEN n.created ELSE n.publishedFrom END AS HIDDEN sort_order')
            ->orderBy('sort_order', 'DESC')->addOrderBy('n.id', 'ASC')
            ->setFirstResult($offset)->setMaxResults($limit)->getQuery()->getResult();

        return [
            'items' => array_map(fn (News $news) => $this->summary($news) + [
                'created' => $this->formatTimestamp($news->getCreated()),
                'lastModified' => $this->formatTimestamp($news->getLastModified()),
            ], $items),
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
        ];
    }

    #[McpTool(name: 'news_get', description: 'Get a news entry including HTML and its read-only image URL.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function get(int $id): array
    {
        $this->requireRole('ROLE_ADMIN_NEWS');

        return $this->details($this->find($id));
    }

    #[McpTool(name: 'news_create', description: 'Create news with an HTML body. publishedFrom is the start of visibility, publishedTo the end; null means no corresponding time limit. If both are null, the news is immediately visible indefinitely. Dates must be ISO 8601 with timezone (e.g. 2026-01-02T12:30:00+01:00); converted to the app timezone and stored to the minute. Suggested HTML style: Bootstrap classes such as mb-5 and btn btn-primary, centered h1 and h4 section headings; external links opening in a new tab should use target="_blank" rel="noopener". Scripts are removed.')]
    public function create(
        #[Schema(minLength: 1, maxLength: 255)] string $title,
        string $content,
        ?string $publishedFrom = null,
        ?string $publishedTo = null,
    ): array {
        $this->requireRole('ROLE_ADMIN_NEWS');
        $entity = new News();
        $data = $this->normalizeDates(compact('title', 'content', 'publishedFrom', 'publishedTo'));
        $this->submit(NewsType::class, $entity, $data, ['html5_dates' => true]);
        $this->service->save($entity);

        return $this->details($entity);
    }

    #[McpTool(name: 'news_update', description: 'Partially update news; the image is unchanged. Omitted fields stay unchanged; null clears a field (title cannot be cleared). publishedFrom and publishedTo set the visibility start and end; null removes the corresponding time limit, and both null means immediately visible indefinitely. Dates must be ISO 8601 with timezone and are stored to the minute in the app timezone. Suggested HTML style: Bootstrap classes such as mb-5 and btn btn-primary, centered h1 and h4 section headings; external links opening in a new tab should use target="_blank" rel="noopener". Scripts are removed. expectedLastModified optionally checks for changes at second precision.')]
    public function update(
        int $id,
        #[Schema(type: 'object', properties: [
            'title' => ['type' => ['string', 'null'], 'maxLength' => 255],
            'content' => ['type' => ['string', 'null']],
            'publishedFrom' => ['type' => ['string', 'null']],
            'publishedTo' => ['type' => ['string', 'null']],
        ], additionalProperties: false)] array $fields,
        ?string $expectedLastModified = null,
    ): array {
        $this->requireRole('ROLE_ADMIN_NEWS');
        $entity = $this->find($id);
        $write = function () use ($entity, $fields): array {
            $this->submit(NewsType::class, $entity, $this->normalizeDates($fields), ['html5_dates' => true]);
            $this->service->save($entity);

            return $this->details($entity);
        };

        return null === $expectedLastModified ? $write() : $this->guardedWrite($entity, $expectedLastModified, $write);
    }

    #[McpTool(name: 'news_patch', description: 'Replace exact HTML text in order. Each oldText must occur exactly once; all edits are atomic. Use dryRun to preview the actual processed HTML diff. Suggested style: Bootstrap classes such as mb-5 and btn btn-primary, centered h1 and h4 section headings; external links opening in a new tab should use target="_blank" rel="noopener". Scripts are removed.')]
    public function patch(
        int $id,
        #[Schema(minItems: 1, maxItems: 50, items: [
            'type' => 'object',
            'properties' => ['oldText' => ['type' => 'string', 'minLength' => 1], 'newText' => ['type' => 'string']],
            'required' => ['oldText', 'newText'],
            'additionalProperties' => false,
        ])] array $edits,
        ?string $expectedLastModified = null,
        bool $dryRun = false,
    ): array {
        $this->requireRole('ROLE_ADMIN_NEWS', true);
        $entity = $this->service->getById($id);
        if (null === $entity) {
            throw $this->toolError('not_found', 'News not found.');
        }

        return $this->guardedWrite($entity, $expectedLastModified, function () use ($entity, $edits, $dryRun): array {
            $before = $entity->getContent() ?? '';
            $html = $this->applyEdits($before, $edits);
            $modifierId = $entity->getModifierId();
            try {
                $this->submitPatchedHtml(NewsType::class, $entity, $html, ['html5_dates' => true]);
                $diff = $this->htmlDiff($before, $entity->getContent() ?? '');
            } finally {
                if ($dryRun) {
                    $entity->setContent($before);
                    $entity->setModifierId($modifierId);
                }
            }
            if (!$dryRun) {
                $this->service->save($entity);
            }

            $details = $this->details($entity);
            unset($details['content']);
            return $details + ['editsApplied' => count($edits), 'dryRun' => $dryRun, 'diff' => $diff];
        });
    }

    private function find(int $id): News
    {
        $news = $this->service->getById($id);
        if (null === $news) {
            throw $this->toolError('not_found', 'News not found.');
        }

        return $news;
    }

    private function normalizeDates(array $data): array
    {
        foreach (['publishedFrom', 'publishedTo'] as $field) {
            if (!isset($data[$field])) {
                continue;
            }
            $date = $this->parseDate($data[$field], $field);
            $data[$field] = $date->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d\TH:i');
        }

        return $data;
    }

    private function parseDate(string $value, string $field): \DateTimeImmutable
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:\d{2})$/D', $value)) {
            throw $this->toolError('validation_failed', $field.': Expected an ISO 8601 date with an offset.', ['fields' => [$field]]);
        }
        try {
            $date = new \DateTimeImmutable($value);
        } catch (\DateMalformedStringException) {
            throw $this->toolError('validation_failed', $field.': Invalid date.', ['fields' => [$field]]);
        }
        $errors = \DateTimeImmutable::getLastErrors();
        if (false !== $errors && ($errors['warning_count'] || $errors['error_count'])) {
            throw $this->toolError('validation_failed', $field.': Invalid date.', ['fields' => [$field]]);
        }

        return $date;
    }

    private function summary(News $news): array
    {
        return [
            'id' => $news->getId(),
            'title' => $news->getTitle(),
            'publishedFrom' => $this->formatTimestamp($news->getPublishedFrom()),
            'publishedTo' => $this->formatTimestamp($news->getPublishedTo()),
            'isActive' => $news->isActive(),
            'hasImage' => !empty($news->getImage()?->getName()),
        ];
    }

    private function details(News $news): array
    {
        $image = $this->uploader->asset($news, 'imageFile');

        return $this->summary($news) + [
            'content' => $news->getContent(),
            'imageUrl' => null !== $image ? $this->urlHelper->getAbsoluteUrl($image) : null,
            'adminEditUrl' => $this->router->generate('admin_news_edit', ['id' => $news->getId()], UrlGeneratorInterface::ABSOLUTE_URL),
            'publicUrl' => $this->router->generate('news_detail', ['id' => $news->getId()], UrlGeneratorInterface::ABSOLUTE_URL),
        ] + $this->history($news);
    }
}
