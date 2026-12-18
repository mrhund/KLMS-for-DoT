<?php

namespace App\Mcp;

use App\Entity\Faq;
use App\Form\FaqType;
use App\Repository\FaqRepository;
use App\Service\FaqService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class FaqTools extends AbstractFormTool
{
    public function __construct(
        FormFactoryInterface $forms,
        Security $security,
        UrlGeneratorInterface $router,
        private readonly EntityManagerInterface $em,
        TranslatorInterface $translator,
        private readonly FaqRepository $repository,
        private readonly FaqService $service,
    ) {
        parent::__construct($forms, $security, $router, $em, $translator);
    }

    #[McpTool(name: 'faq_list', description: 'List FAQs ordered by priority. Includes active and inactive FAQs unless activeOnly is true.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function list(#[Schema(minimum: 1)] int $limit = 50, #[Schema(minimum: 0)] int $offset = 0, bool $activeOnly = false): array
    {
        $this->requireRole('ROLE_ADMIN_CONTENT', true);
        $query = $this->repository->createQueryBuilder('faq');
        if ($activeOnly) {
            $query->andWhere('faq.active = :active')->setParameter('active', true);
        }
        $count = clone $query;
        $total = (int) $count->select('COUNT(faq.id)')->getQuery()->getSingleScalarResult();
        $items = $query->orderBy('faq.priority', 'ASC')->addOrderBy('faq.id', 'ASC')
            ->setFirstResult($offset)->setMaxResults($limit)->getQuery()->getResult();

        return [
            'items' => array_map(fn (Faq $faq) => $this->details($faq), $items),
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
        ];
    }

    #[McpTool(name: 'faq_create', description: 'Create a FAQ with a question and HTML answer. Priority defaults to 0 and active defaults to true.')]
    public function create(
        #[Schema(minLength: 1)] string $question,
        string $answer,
        #[Schema(minimum: 0)] int $priority = 0,
        bool $active = true,
    ): array {
        $this->requireRole('ROLE_ADMIN_CONTENT', true);
        if ('' === trim($question)) {
            throw $this->toolError('validation_failed', 'question: The question cannot be blank.', ['fields' => ['question']]);
        }
        $faq = $this->service->createFaq();
        $this->submitFaq($faq, compact('question', 'answer', 'priority', 'active'));
        $this->service->saveFaq($faq);

        return $this->details($faq);
    }

    #[McpTool(name: 'faq_update', description: 'Partially update a FAQ. Omitted fields remain unchanged; priority controls order. No conflict detection is available.')]
    public function update(
        int $id,
        #[Schema(type: 'object', properties: [
            'question' => ['type' => 'string', 'minLength' => 1],
            'answer' => ['type' => 'string'],
            'priority' => ['type' => 'integer', 'minimum' => 0],
            'active' => ['type' => 'boolean'],
        ], additionalProperties: false)] array $fields,
    ): array {
        $this->requireRole('ROLE_ADMIN_CONTENT', true);
        $faq = $this->find($id);

        return $this->lockedWrite($faq, function () use ($faq, $fields): array {
            $this->submitFaq($faq, $fields);
            $this->service->saveFaq($faq);

            return $this->details($faq);
        });
    }

    #[McpTool(name: 'faq_patch', description: 'Replace exact FAQ answer HTML fragments in order. Each oldText must occur exactly once. Use dryRun to preview the processed diff. No conflict detection is available.')]
    public function patch(
        int $id,
        #[Schema(minItems: 1, maxItems: 50, items: [
            'type' => 'object',
            'properties' => ['oldText' => ['type' => 'string', 'minLength' => 1], 'newText' => ['type' => 'string']],
            'required' => ['oldText', 'newText'],
            'additionalProperties' => false,
        ])] array $edits,
        bool $dryRun = false,
    ): array {
        $this->requireRole('ROLE_ADMIN_CONTENT', true);
        $faq = $this->find($id);

        return $this->lockedWrite($faq, function () use ($faq, $edits, $dryRun): array {
            $before = $faq->getAnswer();
            $answer = $this->applyEdits($before, $edits);
            try {
                $this->submitFaq($faq, ['answer' => $answer]);
                $diff = $this->htmlDiff($before, $faq->getAnswer());
            } finally {
                if ($dryRun) {
                    $faq->setAnswer($before);
                }
            }
            if (!$dryRun) {
                $this->service->saveFaq($faq);
            }
            $result = $this->details($faq);
            unset($result['answer']);

            return $result + ['editsApplied' => count($edits), 'dryRun' => $dryRun, 'diff' => $diff];
        });
    }

    private function find(int $id): Faq
    {
        return $this->repository->find($id) ?? throw $this->toolError('not_found', 'FAQ not found.');
    }

    private function submitFaq(Faq $faq, array $fields): void
    {
        $this->submit(FaqType::class, $faq, $fields);
    }

    private function lockedWrite(Faq $faq, callable $write): array
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $this->em->refresh($faq, LockMode::PESSIMISTIC_WRITE);
            $result = $write();
            $connection->commit();

            return $result;
        } catch (\Throwable $e) {
            $connection->rollBack();
            if ($this->em->isOpen()) {
                $this->em->detach($faq);
            }
            throw $e;
        }
    }

    private function details(Faq $faq): array
    {
        return [
            'id' => $faq->getId(),
            'question' => $faq->getQuestion(),
            'answer' => $faq->getAnswer(),
            'priority' => $faq->getPriority(),
            'active' => $faq->isActive(),
        ];
    }
}
