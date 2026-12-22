<?php

namespace App\Mcp;

use App\Entity\Traits\HistoryAwareEntity;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Exception\ToolCallException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

abstract class AbstractFormTool
{
    public function __construct(
        private readonly FormFactoryInterface $forms,
        private readonly Security $security,
        protected readonly UrlGeneratorInterface $router,
        private readonly EntityManagerInterface $entityManager,
        private readonly TranslatorInterface $translator,
    ) {
    }

    protected function requireRole(string $role, bool $structuredError = true): void
    {
        if (!$this->security->isGranted($role)) {
            if ($structuredError) {
                throw $this->toolError('forbidden', 'You do not have permission to use this tool.');
            }
            throw new ToolCallException('You do not have permission to use this tool.');
        }
    }

    protected function submit(string $type, object $entity, array $data, array $options = []): void
    {
        if (array_key_exists('title', $data) && (null === $data['title'] || '' === trim($data['title']))) {
            throw $this->toolError('validation_failed', 'title: The title cannot be blank.', ['fields' => ['title']]);
        }

        $form = $this->forms->create($type, $entity, ['csrf_protection' => false] + $options);
        $form->submit($data, false);
        if (!$form->isValid()) {
            $errors = [];
            $fields = [];
            foreach ($form->getErrors(true) as $error) {
                $message = match ($error->getMessageTemplate()) {
                    'Nur Kleinbuchstaben und Bindestriche sind hier erlaubt.' => 'Only lowercase letters and hyphens are allowed.',
                    default => $error->getMessageTemplate(),
                };
                $errors[] = $error->getOrigin()->getName().': '.$this->translator->trans(
                    $message,
                    $error->getMessageParameters(),
                    'mcp',
                    'en',
                );
                $fields[] = $error->getOrigin()->getName();
            }
            throw $this->toolError('validation_failed', implode("\n", $errors), ['fields' => array_values(array_unique($fields))]);
        }
    }

    protected function history(HistoryAwareEntity $entity): array
    {
        return [
            'created' => $this->formatTimestamp($entity->getCreated()),
            'lastModified' => $this->formatTimestamp($entity->getLastModified()),
            'authorId' => $entity->getAuthorId()?->toString(),
            'modifierId' => $entity->getModifierId()?->toString(),
        ];
    }

    protected function guardedWrite(HistoryAwareEntity $entity, ?string $expectedLastModified, callable $write): array
    {
        $expected = null;
        if (null !== $expectedLastModified) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:\d{2})$/D', $expectedLastModified)) {
                throw $this->toolError('validation_failed', 'expectedLastModified must be an ISO 8601 date with an offset.', ['fields' => ['expectedLastModified']]);
            }
            try {
                $expected = new \DateTimeImmutable($expectedLastModified);
            } catch (\DateMalformedStringException) {
                throw $this->toolError('validation_failed', 'Invalid expectedLastModified.', ['fields' => ['expectedLastModified']]);
            }
            $errors = \DateTimeImmutable::getLastErrors();
            if (false !== $errors && ($errors['warning_count'] || $errors['error_count'])) {
                throw $this->toolError('validation_failed', 'Invalid expectedLastModified.', ['fields' => ['expectedLastModified']]);
            }
        }

        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $this->entityManager->refresh($entity, LockMode::PESSIMISTIC_WRITE);
            $current = $entity->getLastModified();
            if (null !== $expected && (null === $current || $expected->getTimestamp() !== $current->getTimestamp())) {
                throw $this->toolError('conflict', 'The object was modified since expectedLastModified.', [
                    'currentLastModified' => $this->formatTimestamp($current),
                    'modifierId' => $entity->getModifierId()?->toString(),
                ]);
            }
            $result = $write();
            $connection->commit();

            return $result;
        } catch (\Throwable $e) {
            $connection->rollBack();
            if ($this->entityManager->isOpen()) {
                $this->entityManager->detach($entity);
            }
            throw $e;
        }
    }

    protected function toolError(string $code, string $message, array $details = []): ToolCallException
    {
        return new ToolCallException(json_encode(['error' => [
            'code' => $code,
            'message' => $message,
            'details' => (object) $details,
        ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    protected function submitPatchedHtml(string $type, HistoryAwareEntity $entity, string $html, array $options = []): void
    {
        $this->submit($type, $entity, ['content' => $html], $options);
    }

    protected function applyEdits(string $html, array $edits): string
    {
        if (count($edits) < 1 || count($edits) > 50) {
            throw $this->toolError('validation_failed', 'Provide between 1 and 50 edits.', ['fields' => ['edits']]);
        }
        foreach ($edits as $index => $edit) {
            if (!is_array($edit) || !isset($edit['oldText'], $edit['newText']) || !is_string($edit['oldText']) || !is_string($edit['newText']) || '' === $edit['oldText'] || count($edit) !== 2) {
                throw $this->toolError('validation_failed', 'Each edit requires a non-empty oldText and a newText.', ['editIndex' => $index]);
            }
            $count = 0;
            $offset = 0;
            while (false !== ($position = strpos($html, $edit['oldText'], $offset))) {
                ++$count;
                $offset = $position + 1;
            }
            if (0 === $count) {
                throw $this->toolError('no_match', 'oldText was not found.', ['editIndex' => $index]);
            }
            if (1 !== $count) {
                throw $this->toolError('ambiguous_match', 'oldText occurs more than once.', ['editIndex' => $index, 'count' => $count]);
            }
            $position = strpos($html, $edit['oldText']);
            $html = substr_replace($html, $edit['newText'], $position, strlen($edit['oldText']));
        }

        return $html;
    }

    protected function htmlDiff(string $before, string $after): string
    {
        if ($before === $after) {
            return '';
        }
        $start = 0;
        $oldEnd = strlen($before);
        $newEnd = strlen($after);
        while ($start < $oldEnd && $start < $newEnd && $before[$start] === $after[$start]) {
            ++$start;
        }
        while ($start > 0 && $start < strlen($before) && (ord($before[$start]) & 0xC0) === 0x80) {
            --$start;
        }
        while ($oldEnd > $start && $newEnd > $start && $before[$oldEnd - 1] === $after[$newEnd - 1]) {
            --$oldEnd;
            --$newEnd;
        }
        while ($oldEnd < strlen($before) && (ord($before[$oldEnd]) & 0xC0) === 0x80) {
            ++$oldEnd;
            ++$newEnd;
        }

        $prefix = mb_substr(substr($before, 0, $start), -50, null, 'UTF-8');
        $suffix = mb_substr(substr($before, $oldEnd), 0, 50, 'UTF-8');
        $oldExcerpt = $prefix.substr($before, $start, $oldEnd - $start).$suffix;
        $newExcerpt = $prefix.substr($after, $start, $newEnd - $start).$suffix;

        return '- '.str_replace("\n", "\n- ", $oldExcerpt)
            ."\n+ ".str_replace("\n", "\n+ ", $newExcerpt);
    }

    protected function formatTimestamp(?\DateTimeInterface $date): ?string
    {
        return null === $date ? null : \DateTimeImmutable::createFromInterface($date)
            ->setTimezone(new \DateTimeZone('Europe/Vienna'))->format(\DateTimeInterface::ATOM);
    }
}
