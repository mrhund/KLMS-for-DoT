<?php

namespace App\Mcp;

use App\Entity\Content;
use App\Entity\Navigation;
use App\Entity\NavigationNode;
use App\Entity\NavigationNodeContent;
use App\Entity\NavigationNodeRoot;
use App\Entity\NavigationNodeTeamsite;
use App\Entity\News;
use App\Entity\Teamsite;
use App\Repository\NavigationRepository;
use App\Service\NavigationService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class MenuTools extends AbstractFormTool
{
    public function __construct(
        FormFactoryInterface $forms,
        Security $security,
        UrlGeneratorInterface $router,
        private readonly EntityManagerInterface $em,
        TranslatorInterface $translator,
        private readonly NavigationRepository $repository,
        private readonly NavigationService $service,
    ) {
        parent::__construct($forms, $security, $router, $em, $translator);
    }

    #[McpTool(name: 'menu_list', description: 'List existing main and footer navigation trees without creating missing menus.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function list(): array
    {
        $this->requireRole('ROLE_ADMIN_CONTENT', true);
        $menus = $this->repository->findByNames(NavigationService::NAV_LOCATION_KEYS);
        usort($menus, fn (Navigation $a, Navigation $b) => strcmp($a->getName(), $b->getName()));

        return ['menus' => array_map(fn (Navigation $menu) => $this->describe($menu), $menus)];
    }

    #[McpTool(name: 'teamsite_list', description: 'List teamsites available as menu targets.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function listTeamsites(): array
    {
        $this->requireRole('ROLE_ADMIN_CONTENT', true);
        $teamsites = $this->em->getRepository(Teamsite::class)->findBy([], ['id' => 'ASC']);

        return ['items' => array_map(fn (Teamsite $teamsite) => [
            'id' => $teamsite->getId(),
            'title' => $teamsite->getTitle(),
        ], $teamsites)];
    }

    #[McpTool(name: 'menu_update', description: 'Atomically apply add, move, rename and remove operations to an existing menu. parentId may be null for the root. Node IDs may change after saving. No conflict detection is available.', annotations: new ToolAnnotations(destructiveHint: true))]
    public function update(
        string $key,
        #[Schema(minItems: 1, items: [
            'type' => 'object',
            'properties' => [
                'op' => ['type' => 'string', 'enum' => ['add', 'move', 'rename', 'remove']],
                'id' => ['type' => 'integer'],
                'parentId' => ['type' => ['integer', 'null']],
                'position' => ['type' => 'integer', 'minimum' => 0],
                'label' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                'url' => ['type' => 'string'],
                'target' => [
                    'type' => 'object',
                    'properties' => ['type' => ['type' => 'string', 'enum' => ['content', 'news', 'teamsite']], 'id' => ['type' => 'integer']],
                    'required' => ['type', 'id'],
                    'additionalProperties' => false,
                ],
            ],
            'required' => ['op'],
            'additionalProperties' => false,
        ])] array $ops,
    ): array {
        $this->requireRole('ROLE_ADMIN_CONTENT', true);
        if (!in_array($key, NavigationService::NAV_LOCATION_KEYS, true)) {
            throw $this->toolError('not_found', 'Menu not found.');
        }
        $menu = $this->repository->findOneByName($key);
        if (null === $menu) {
            throw $this->toolError('not_found', 'Menu not found.');
        }

        $connection = $this->em->getConnection();
        $level = $connection->getTransactionNestingLevel();
        $connection->beginTransaction();
        try {
            $this->em->refresh($menu, LockMode::PESSIMISTIC_WRITE);
            $root = $this->tree($menu);
            foreach ($ops as $index => $op) {
                $this->applyOperation($root, $op, $index);
            }
            $this->checkDepth($root, 0, $menu->getMaxDepth());
            if (!$this->service->parseNav($menu, $this->toServiceTree($root))) {
                throw $this->toolError('validation_failed', 'The navigation could not be saved.');
            }
            $result = ['menus' => [$this->describe($menu)]];
            $connection->commit();

            return $result;
        } catch (\Throwable $e) {
            while ($connection->getTransactionNestingLevel() > $level) {
                $connection->rollBack();
            }
            if ($this->em->isOpen()) {
                $this->em->detach($menu);
            }
            throw $e;
        }
    }

    private function describe(Navigation $menu): array
    {
        $root = $this->tree($menu);

        return [
            'key' => $menu->getName(),
            'rootId' => $root->id,
            'maxDepth' => $menu->getMaxDepth(),
            'items' => array_map(fn (\stdClass $node, int $position) => $this->describeNode($node, $position), $root->children, array_keys($root->children)),
        ];
    }

    private function describeNode(\stdClass $node, int $position): array
    {
        $target = match ($node->type) {
            NavigationNode::NAV_NODE_TYPE_CONTENT, NavigationNode::NAV_NODE_TYPE_TEAMSITE => ['type' => $node->type, 'id' => $node->targetId],
            default => null,
        };
        if (NavigationNode::NAV_NODE_TYPE_PATH === $node->type && preg_match('~^/news/(\d+)$~D', $node->path, $matches)) {
            $target = ['type' => 'news', 'id' => (int) $matches[1]];
        }

        return [
            'id' => $node->id,
            'label' => $node->name,
            'position' => $position,
            'target' => $target,
            'url' => $node->path,
            'children' => array_map(fn (\stdClass $child, int $position) => $this->describeNode($child, $position), $node->children, array_keys($node->children)),
        ];
    }

    private function tree(Navigation $menu): \stdClass
    {
        $nodes = $menu->getNodes()->toArray();
        usort($nodes, fn (NavigationNode $a, NavigationNode $b) => $a->getLft() <=> $b->getLft());
        if (!$nodes || !$nodes[0] instanceof NavigationNodeRoot) {
            throw $this->toolError('validation_failed', 'Menu has no valid root.');
        }
        $index = 0;
        $root = $this->readNode($nodes, $index);
        if ($index !== count($nodes)) {
            throw $this->toolError('validation_failed', 'Menu tree is invalid.');
        }

        return $root;
    }

    private function readNode(array $nodes, int &$index): \stdClass
    {
        $entity = $nodes[$index++];
        if ($entity->getLft() >= $entity->getRgt()) {
            throw $this->toolError('validation_failed', 'Menu tree is invalid.');
        }
        $targetId = match (true) {
            $entity instanceof NavigationNodeContent => $entity->getContent()?->getId(),
            $entity instanceof NavigationNodeTeamsite => $entity->getTeamsite()?->getId(),
            default => null,
        };
        if (($entity instanceof NavigationNodeContent || $entity instanceof NavigationNodeTeamsite) && null === $targetId) {
            throw $this->toolError('validation_failed', 'Menu contains a missing target.');
        }
        $node = (object) [
            'id' => $entity->getId(), 'name' => $entity->getName(), 'type' => $entity->getType(),
            'targetId' => $targetId, 'path' => $entity->getPath(), 'children' => [],
        ];
        while (isset($nodes[$index]) && $nodes[$index]->getLft() < $entity->getRgt()) {
            if ($nodes[$index]->getLft() <= $entity->getLft() || $nodes[$index]->getRgt() >= $entity->getRgt()) {
                throw $this->toolError('validation_failed', 'Menu tree is invalid.');
            }
            $node->children[] = $this->readNode($nodes, $index);
        }

        return $node;
    }

    private function applyOperation(\stdClass $root, array $op, int $index): void
    {
        $kind = $op['op'] ?? '';
        $required = match ($kind) {
            'add' => ['label', 'position'],
            'move' => ['id', 'position'],
            'rename' => ['id', 'label'],
            'remove' => ['id'],
            default => throw $this->toolError('validation_failed', 'Unknown menu operation.', ['opIndex' => $index]),
        };
        $allowed = match ($kind) {
            'add' => ['op', 'parentId', 'position', 'label', 'target', 'url'],
            'move' => ['op', 'id', 'parentId', 'position'],
            'rename' => ['op', 'id', 'label'],
            'remove' => ['op', 'id'],
        };
        if (array_diff($required, array_keys($op)) || array_diff(array_keys($op), $allowed)) {
            throw $this->toolError('validation_failed', 'Invalid fields for menu operation.', ['opIndex' => $index]);
        }
        if (isset($op['label']) && '' === trim($op['label'])) {
            throw $this->toolError('validation_failed', 'Menu label cannot be empty.', ['opIndex' => $index]);
        }
        if ('add' === $kind) {
            $parent = $this->parent($root, $op['parentId'] ?? null, $index);
            $node = $this->newNode($op, $index);
            $this->insert($parent, $node, $op['position'], $index);
            return;
        }
        $parent = $this->findParent($root, $op['id']);
        if (null === $parent) {
            throw $this->toolError('not_found', 'Menu item not found.', ['opIndex' => $index]);
        }
        $nodeIndex = array_search($op['id'], array_column($parent->children, 'id'), true);
        $node = $parent->children[$nodeIndex];
        if ('rename' === $kind) {
            $node->name = $op['label'];
            return;
        }
        if ('remove' === $kind) {
            array_splice($parent->children, $nodeIndex, 1);
            return;
        }
        $destination = $this->parent($root, $op['parentId'] ?? null, $index);
        if ($destination === $node || null !== $this->findNode($node, $destination->id)) {
            throw $this->toolError('validation_failed', 'Cannot move an item into itself or its descendants.', ['opIndex' => $index]);
        }
        array_splice($parent->children, $nodeIndex, 1);
        $this->insert($destination, $node, $op['position'], $index);
    }

    private function newNode(array $op, int $index): \stdClass
    {
        if (isset($op['target'], $op['url'])) {
            throw $this->toolError('validation_failed', 'Provide a target or a URL, not both.', ['opIndex' => $index]);
        }
        $type = NavigationNode::NAV_NODE_TYPE_EMPTY;
        $path = null;
        $targetId = null;
        if (isset($op['target'])) {
            $target = $op['target'];
            $class = match ($target['type']) {
                'content' => Content::class,
                'news' => News::class,
                'teamsite' => Teamsite::class,
            };
            if (null === $this->em->find($class, $target['id'])) {
                throw $this->toolError('not_found', 'Menu target not found.', ['opIndex' => $index]);
            }
            $type = match ($target['type']) {
                'content' => NavigationNode::NAV_NODE_TYPE_CONTENT,
                'news' => NavigationNode::NAV_NODE_TYPE_PATH,
                'teamsite' => NavigationNode::NAV_NODE_TYPE_TEAMSITE,
            };
            $targetId = $target['id'];
            $path = '/'.$target['type'].'/'.$target['id'];
        } elseif (isset($op['url'])) {
            $type = NavigationNode::NAV_NODE_TYPE_PATH;
            $path = $op['url'];
            if (mb_strlen($path) > 50 || !preg_match('%'.NavigationService::URL_REGEX.'%', $path)) {
                throw $this->toolError('validation_failed', 'Invalid menu URL or URL longer than 50 characters.', ['opIndex' => $index]);
            }
        }

        return (object) ['id' => null, 'name' => $op['label'], 'type' => $type, 'targetId' => $targetId, 'path' => $path, 'children' => []];
    }

    private function parent(\stdClass $root, ?int $id, int $index): \stdClass
    {
        return (null === $id ? $root : $this->findNode($root, $id))
            ?? throw $this->toolError('not_found', 'Parent menu item not found.', ['opIndex' => $index]);
    }

    private function findNode(\stdClass $node, int $id): ?\stdClass
    {
        if ($node->id === $id) {
            return $node;
        }
        foreach ($node->children as $child) {
            if (null !== ($found = $this->findNode($child, $id))) {
                return $found;
            }
        }

        return null;
    }

    private function findParent(\stdClass $node, int $id): ?\stdClass
    {
        foreach ($node->children as $child) {
            if ($child->id === $id) {
                return $node;
            }
            if (null !== ($found = $this->findParent($child, $id))) {
                return $found;
            }
        }

        return null;
    }

    private function insert(\stdClass $parent, \stdClass $node, int $position, int $index): void
    {
        if ($position < 0 || $position > count($parent->children)) {
            throw $this->toolError('validation_failed', 'Menu position is out of range.', ['opIndex' => $index]);
        }
        array_splice($parent->children, $position, 0, [$node]);
    }

    private function checkDepth(\stdClass $node, int $depth, ?int $maxDepth): void
    {
        if (null !== $maxDepth && $depth > $maxDepth) {
            throw $this->toolError('validation_failed', 'Menu exceeds its maximum depth.');
        }
        foreach ($node->children as $child) {
            $this->checkDepth($child, $depth + 1, $maxDepth);
        }
    }

    private function toServiceTree(\stdClass $node): array
    {
        return [
            'name' => $node->name,
            'path' => $node->path,
            'type' => $node->type,
            'children' => array_map(fn (\stdClass $child) => $this->toServiceTree($child), $node->children),
        ];
    }
}
