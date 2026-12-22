<?php

namespace App\Mcp;

use App\Entity\Media;
use App\Repository\MediaRepository;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class MediaTools extends AbstractFormTool
{
    public function __construct(
        FormFactoryInterface $forms,
        Security $security,
        UrlGeneratorInterface $router,
        EntityManagerInterface $entityManager,
        TranslatorInterface $translator,
        private readonly MediaRepository $repository,
    ) {
        parent::__construct($forms, $security, $router, $entityManager, $translator);
    }

    #[McpTool(name: 'media_list', description: 'List media files. query searches the display and stored filenames; mimeType filters by exact MIME type. Includes images, documents and audio.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function list(
        ?string $query = null,
        ?string $mimeType = null,
        #[Schema(minimum: 1)] int $limit = 50,
        #[Schema(minimum: 0)] int $offset = 0,
    ): array {
        $this->requireRole('ROLE_ADMIN_MEDIA', true);
        $builder = $this->repository->createQueryBuilder('m');
        if (null !== $query) {
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($query));
            $builder->andWhere("(LOWER(m.displayName) LIKE :query ESCAPE '!' OR LOWER(m.fileName) LIKE :query ESCAPE '!')")
                ->setParameter('query', '%'.$escaped.'%');
        }
        if (null !== $mimeType) {
            $builder->andWhere('m.mimeType = :mimeType')->setParameter('mimeType', $mimeType);
        }
        $count = clone $builder;
        $total = (int) $count->select('COUNT(m.id)')->getQuery()->getSingleScalarResult();
        $media = $builder->orderBy('m.displayName', 'ASC')->addOrderBy('m.created', 'ASC')->addOrderBy('m.id', 'ASC')
            ->setFirstResult($offset)->setMaxResults($limit)->getQuery()->getResult();

        return [
            'items' => array_map(fn (Media $item) => [
                'id' => $item->getId(),
                'fileName' => $item->getFileName(),
                'displayName' => $item->getDisplayName(),
                'mimeType' => $item->getMimeType(),
                'url' => $this->router->generate('media', ['name' => $item->getDisplayName()], UrlGeneratorInterface::ABSOLUTE_URL),
                'created' => $this->formatTimestamp($item->getCreated()),
                'lastModified' => $this->formatTimestamp($item->getLastModified()),
            ], $media),
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
        ];
    }
}
