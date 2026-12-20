<?php

namespace App\Mcp;

use App\Repository\ContentRepository;
use App\Repository\FaqRepository;
use App\Repository\NewsRepository;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class SearchTools extends AbstractFormTool
{
    public function __construct(
        FormFactoryInterface $forms,
        Security $security,
        UrlGeneratorInterface $router,
        EntityManagerInterface $entityManager,
        TranslatorInterface $translator,
        private readonly ContentRepository $content,
        private readonly FaqRepository $faqs,
        private readonly NewsRepository $news,
    ) {
        parent::__construct($forms, $security, $router, $entityManager, $translator);
    }

    #[McpTool(name: 'search', description: 'Search content pages, active FAQs and currently visible news. Use keywords: all words of at least two characters must match. Returns short plain-text excerpts and public URLs; use the other list tools for tournaments, bookings, sponsors and shop products.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function search(
        string $query,
        #[Schema(items: ['type' => 'string', 'enum' => ['content', 'faq', 'news']])] array $types = ['content', 'faq', 'news'],
        #[Schema(minimum: 1, maximum: 20)] int $limit = 10,
    ): array {
        $this->requireRole('ROLE_ADMIN', true);
        $query = trim($query);
        $length = mb_strlen($query);
        if ($length < 2 || $length > 100) {
            throw $this->toolError('validation_failed', 'query must contain 2 to 100 characters.', ['fields' => ['query']]);
        }
        $words = array_values(array_unique(array_filter(
            preg_split('/\s+/u', mb_strtolower($query)),
            fn (string $word) => mb_strlen($word) >= 2,
        )));
        if (!$words) {
            throw $this->toolError('validation_failed', 'query must contain a word of at least 2 characters.', ['fields' => ['query']]);
        }

        $items = [];
        if (in_array('content', $types, true)) {
            foreach ($this->content->findAll() as $page) {
                $this->addMatch($items, $words, 'content', $page->getId(), $page->getTitle() ?? '', $page->getContent() ?? '',
                    $this->router->generate('content', ['id' => $page->getId()], UrlGeneratorInterface::ABSOLUTE_URL));
            }
        }
        if (in_array('faq', $types, true)) {
            foreach ($this->faqs->findBy(['active' => true]) as $faq) {
                $this->addMatch($items, $words, 'faq', $faq->getId(), $faq->getQuestion(), $faq->getAnswer(),
                    $this->router->generate('faq', [], UrlGeneratorInterface::ABSOLUTE_URL));
            }
        }
        if (in_array('news', $types, true)) {
            foreach ($this->news->findActiveOrdered() as $news) {
                $this->addMatch($items, $words, 'news', $news->getId(), $news->getTitle() ?? '', $news->getContent() ?? '',
                    $this->router->generate('news_detail', ['id' => $news->getId()], UrlGeneratorInterface::ABSOLUTE_URL),
                    $news->activeSince()->getTimestamp());
            }
        }

        usort($items, fn (array $a, array $b) =>
            $b['_titleMatch'] <=> $a['_titleMatch']
            ?: $b['matches'] <=> $a['matches']
            ?: strcmp($a['type'], $b['type'])
            ?: $b['_date'] <=> $a['_date']
            ?: $a['id'] <=> $b['id']
        );
        $total = count($items);
        $items = array_slice($items, 0, $limit);
        foreach ($items as &$item) {
            unset($item['_titleMatch'], $item['_date']);
        }
        unset($item);

        return ['items' => $items, 'total' => $total];
    }

    private function addMatch(array &$items, array $words, string $type, int $id, string $title, string $html, string $url, int $date = 0): void
    {
        $text = $this->plainText($html);
        $lowerTitle = mb_strtolower($title);
        $lowerText = mb_strtolower($text);
        $matches = 0;
        $titleMatch = false;
        $firstPosition = null;
        $firstLength = 0;
        foreach ($words as $word) {
            $titleCount = mb_substr_count($lowerTitle, $word);
            $textCount = mb_substr_count($lowerText, $word);
            if (0 === $titleCount && 0 === $textCount) {
                return;
            }
            $matches += $titleCount + $textCount;
            $titleMatch = $titleMatch || $titleCount > 0;
            $position = mb_strpos($lowerText, $word);
            if (false !== $position && (null === $firstPosition || $position < $firstPosition)) {
                $firstPosition = $position;
                $firstLength = mb_strlen($word);
            }
        }
        $items[] = [
            'type' => $type,
            'id' => $id,
            'title' => $title,
            'snippet' => $this->snippet('' === $text ? $title : $text, $firstPosition ?? 0, $firstLength),
            'matches' => $matches,
            'publicUrl' => $url,
            '_titleMatch' => $titleMatch,
            '_date' => $date,
        ];
    }

    private function plainText(string $html): string
    {
        if ('' === $html) {
            return '';
        }
        $document = new \DOMDocument();
        if (!$document->loadHTML('<?xml encoding="UTF-8"><body>'.$html.'</body>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            throw new \RuntimeException('Could not parse search content.');
        }
        $body = $document->getElementsByTagName('body')->item(0);
        if (null === $body) {
            throw new \RuntimeException('Could not find search content.');
        }

        return trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $this->nodeText($body)));
    }

    private function nodeText(\DOMNode $node): string
    {
        if ($node instanceof \DOMText) {
            return $node->nodeValue;
        }
        if (!$node instanceof \DOMElement || in_array(strtolower($node->tagName), ['script', 'style', 'template', 'noscript'], true)
            || $node->hasAttribute('hidden')) {
            return '';
        }
        $block = in_array(strtolower($node->tagName), ['address', 'article', 'blockquote', 'br', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'li', 'p', 'section', 'table', 'td', 'th', 'tr'], true);
        $text = $block ? ' ' : '';
        foreach ($node->childNodes as $child) {
            $text .= $this->nodeText($child);
        }

        return $text.($block ? ' ' : '');
    }

    private function snippet(string $text, int $position, int $matchLength): string
    {
        $start = max(0, $position - min(60, 148 - $matchLength));
        $excerpt = mb_substr($text, $start, 148);
        $end = $start + mb_strlen($excerpt);
        if ($start > 0 && ' ' !== mb_substr($text, $start - 1, 1) && ' ' !== mb_substr($text, $start, 1)) {
            $space = mb_strpos($excerpt, ' ');
            if (false !== $space && $start + $space < $position) {
                $excerpt = mb_substr($excerpt, $space + 1);
            }
        }
        if ($end < mb_strlen($text) && ' ' !== mb_substr($text, $end - 1, 1) && ' ' !== mb_substr($text, $end, 1)) {
            $space = mb_strrpos($excerpt, ' ');
            if (false !== $space && $end - mb_strlen($excerpt) + $space >= $position + $matchLength) {
                $excerpt = mb_substr($excerpt, 0, $space);
            }
        }

        return ($start > 0 ? '…' : '').trim($excerpt).($end < mb_strlen($text) ? '…' : '');
    }
}
