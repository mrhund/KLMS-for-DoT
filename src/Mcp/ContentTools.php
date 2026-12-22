<?php

namespace App\Mcp;

use App\Entity\Content;
use App\Form\ContentType;
use App\Repository\NavigationNodeRepository;
use App\Service\ContentService;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ContentTools extends AbstractFormTool
{
    public function __construct(
        FormFactoryInterface $forms,
        Security $security,
        UrlGeneratorInterface $router,
        private readonly EntityManagerInterface $entityManager,
        TranslatorInterface $translator,
        private readonly ContentService $service,
        private readonly NavigationNodeRepository $navigationNodes,
    ) {
        parent::__construct($forms, $security, $router, $entityManager, $translator);
    }

    #[McpTool(name: 'content_list', description: 'List content pages. includeContent adds HTML; by default all pages are returned, limit and offset enable pagination. inMenu indicates a structured navigation link, not public accessibility.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function list(#[Schema(minimum: 1)] ?int $limit = null, #[Schema(minimum: 0)] int $offset = 0, bool $includeContent = false): array
    {
        $this->requireRole('ROLE_ADMIN_CONTENT');
        $pages = array_values($this->service->getAll());
        usort($pages, fn (Content $a, Content $b) => $a->getId() <=> $b->getId());
        $total = count($pages);
        $pages = array_slice($pages, $offset, $limit);
        $inMenu = [];
        foreach ($this->navigationNodes->findAllContent() as $node) {
            if (null !== $node->getContent()) {
                $inMenu[$node->getContent()->getId()] = true;
            }
        }

        return [
            'items' => array_map(function (Content $content) use ($inMenu, $includeContent): array {
                $item = $this->summary($content) + [
                    'created' => $this->formatTimestamp($content->getCreated()),
                    'inMenu' => isset($inMenu[$content->getId()]),
                ];
                if ($includeContent) {
                    $item['content'] = $content->getContent();
                }

                return $item;
            }, $pages),
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
        ];
    }

    #[McpTool(name: 'content_get', description: 'Get a content page including HTML by exactly one of id or alias.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function get(?int $id = null, ?string $alias = null): array
    {
        $this->requireRole('ROLE_ADMIN_CONTENT');
        if ((null === $id) === (null === $alias)) {
            throw $this->toolError('validation_failed', 'Provide exactly one of id or alias.', ['fields' => ['id', 'alias']]);
        }
        $content = null !== $id ? $this->service->getById($id) : $this->service->getByAlias($alias);
        if (null === $content) {
            throw $this->toolError('not_found', 'Content not found.');
        }

        return $this->details($content);
    }

    #[McpTool(name: 'content_create', description: 'Create a content page. Alias is optional, unique, up to 255 characters, and uses only lowercase ASCII letters a-z and hyphens; an existing alias returns alias_taken. Content is HTML and may contain scripts. Suggested style: Bootstrap classes such as mb-5 and btn btn-primary, centered h1 and h4 section headings; external links opening in a new tab should use target="_blank" rel="noopener".')]
    public function create(
        #[Schema(minLength: 1, maxLength: 255)] string $title,
        string $content,
        #[Schema(maxLength: 255)] ?string $description = null,
        #[Schema(maxLength: 255)] ?string $alias = null,
    ): array {
        $this->requireRole('ROLE_ADMIN_CONTENT');
        $entity = new Content();
        $this->submitContent($entity, compact('title', 'content', 'description', 'alias'));
        $this->saveContent($entity);

        return $this->details($entity);
    }

    #[McpTool(name: 'content_update', description: 'Partially update a content page. Omitted fields stay unchanged; null clears a field (title cannot be cleared). A duplicate alias returns alias_taken. Content is HTML and may contain scripts. Suggested style: Bootstrap classes such as mb-5 and btn btn-primary, centered h1 and h4 section headings; external links opening in a new tab should use target="_blank" rel="noopener". expectedLastModified optionally checks for changes at second precision.')]
    public function update(
        int $id,
        #[Schema(type: 'object', properties: [
            'title' => ['type' => ['string', 'null'], 'maxLength' => 255],
            'content' => ['type' => ['string', 'null']],
            'description' => ['type' => ['string', 'null'], 'maxLength' => 255],
            'alias' => ['type' => ['string', 'null'], 'maxLength' => 255],
        ], additionalProperties: false)] array $fields,
        ?string $expectedLastModified = null,
    ): array {
        $this->requireRole('ROLE_ADMIN_CONTENT');
        $entity = $this->service->getById($id);
        if (null === $entity) {
            throw $this->toolError('not_found', 'Content not found.');
        }
        $write = function () use ($entity, $fields): array {
            $this->submitContent($entity, $fields);
            $this->saveContent($entity);

            return $this->details($entity);
        };

        return null === $expectedLastModified ? $write() : $this->guardedWrite($entity, $expectedLastModified, $write);
    }

    #[McpTool(name: 'content_patch', description: 'Replace exact HTML text in order. Each oldText must occur exactly once; all edits are atomic. Use dryRun to preview the actual processed HTML diff. Suggested style: Bootstrap classes such as mb-5 and btn btn-primary, centered h1 and h4 section headings; external links opening in a new tab should use target="_blank" rel="noopener". Content may contain scripts.')]
    public function patch(
        #[Schema(minItems: 1, maxItems: 50, items: [
            'type' => 'object',
            'properties' => ['oldText' => ['type' => 'string', 'minLength' => 1], 'newText' => ['type' => 'string']],
            'required' => ['oldText', 'newText'],
            'additionalProperties' => false,
        ])] array $edits,
        ?int $id = null,
        ?string $alias = null,
        ?string $expectedLastModified = null,
        bool $dryRun = false,
    ): array {
        $this->requireRole('ROLE_ADMIN_CONTENT', true);
        if ((null === $id) === (null === $alias)) {
            throw $this->toolError('validation_failed', 'Provide exactly one of id or alias.', ['fields' => ['id', 'alias']]);
        }
        $entity = null !== $id ? $this->service->getById($id) : $this->service->getByAlias($alias);
        if (null === $entity) {
            throw $this->toolError('not_found', 'Content not found.');
        }

        return $this->guardedWrite($entity, $expectedLastModified, function () use ($entity, $edits, $dryRun): array {
            $before = $entity->getContent() ?? '';
            $html = $this->applyEdits($before, $edits);
            $modifierId = $entity->getModifierId();
            try {
                $this->submitPatchedHtml(ContentType::class, $entity, $html);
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
            return $details + [
                'editsApplied' => count($edits),
                'dryRun' => $dryRun,
                'diff' => $diff,
            ];
        });
    }

    private function submitContent(Content $entity, array $fields): void
    {
        try {
            $this->submit(ContentType::class, $entity, $fields);
        } catch (ToolCallException $e) {
            $existing = null === $entity->getAlias() ? null : $this->service->getByAlias($entity->getAlias());
            if (null !== $existing && $existing->getId() !== $entity->getId()) {
                throw $this->toolError('alias_taken', 'alias: This alias is already in use.', ['fields' => ['alias']]);
            }
            throw $e;
        }
    }

    private function saveContent(Content $entity): void
    {
        try {
            $this->service->save($entity);
        } catch (UniqueConstraintViolationException $e) {
            if (null !== $entity->getAlias() && $this->entityManager->getConnection()->fetchOne(
                'SELECT 1 FROM content WHERE alias = ? AND id <> ?',
                [$entity->getAlias(), $entity->getId() ?? 0],
            )) {
                throw $this->toolError('alias_taken', 'alias: This alias is already in use.', ['fields' => ['alias']]);
            }
            throw $e;
        }
    }

    private function summary(Content $content): array
    {
        return [
            'id' => $content->getId(),
            'title' => $content->getTitle(),
            'alias' => $content->getAlias(),
            'description' => $content->getDescription(),
            'lastModified' => $this->formatTimestamp($content->getLastModified()),
        ];
    }

    private function details(Content $content): array
    {
        return $this->summary($content) + [
            'content' => $content->getContent(),
            'adminEditUrl' => $this->router->generate('admin_content_edit', ['id' => $content->getId()], UrlGeneratorInterface::ABSOLUTE_URL),
            'publicUrl' => $this->router->generate('content', ['id' => $content->getId()], UrlGeneratorInterface::ABSOLUTE_URL),
        ] + $this->history($content);
    }
}
