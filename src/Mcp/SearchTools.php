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

    #[McpTool(name: 'search', description: 'Search content pages, active FAQs and currently visible news. All words of at least two characters must match; whole words rank above word beginnings and internal substrings. Returns short plain-text excerpts and public URLs; use the other list tools for tournaments, bookings, sponsors and shop products.', annotations: new ToolAnnotations(readOnlyHint: true))]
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
        if (!$types) {
            throw $this->toolError('validation_failed', 'types must contain at least one type.', ['fields' => ['types']]);
        }
        $phrase = preg_replace('/\s+/u', ' ', mb_strtolower($query));

        $items = [];
        if (in_array('content', $types, true)) {
            foreach ($this->content->findAll() as $page) {
                $this->addMatch($items, $words, $phrase, 'content', $page->getId(), $page->getTitle() ?? '', $page->getContent() ?? '',
                    $this->router->generate('content', ['id' => $page->getId()], UrlGeneratorInterface::ABSOLUTE_URL));
            }
        }
        if (in_array('faq', $types, true)) {
            foreach ($this->faqs->findBy(['active' => true]) as $faq) {
                $this->addMatch($items, $words, $phrase, 'faq', $faq->getId(), $faq->getQuestion(), $faq->getAnswer(),
                    $this->router->generate('faq', [], UrlGeneratorInterface::ABSOLUTE_URL));
            }
        }
        if (in_array('news', $types, true)) {
            foreach ($this->news->findActiveOrdered() as $news) {
                $this->addMatch($items, $words, $phrase, 'news', $news->getId(), $news->getTitle() ?? '', $news->getContent() ?? '',
                    $this->router->generate('news_detail', ['id' => $news->getId()], UrlGeneratorInterface::ABSOLUTE_URL),
                    $news->activeSince()->getTimestamp());
            }
        }

        usort($items, fn (array $a, array $b) =>
            $b['_minQuality'] <=> $a['_minQuality']
            ?: $b['_quality'] <=> $a['_quality']
            ?: $b['_titleMatch'] <=> $a['_titleMatch']
            ?: $b['matches'] <=> $a['matches']
            ?: strcmp($a['type'], $b['type'])
            ?: $b['_date'] <=> $a['_date']
            ?: $a['id'] <=> $b['id']
        );
        $total = count($items);
        $items = array_slice($items, 0, $limit);
        foreach ($items as &$item) {
            unset($item['_minQuality'], $item['_quality'], $item['_titleMatch'], $item['_date']);
        }
        unset($item);

        return ['items' => $items, 'total' => $total];
    }

    private function addMatch(array &$items, array $words, string $phrase, string $type, int $id, string $title, string $html, string $url, int $date = 0): void
    {
        $text = $this->plainText($html);
        $lowerTitle = mb_strtolower($title);
        $lowerText = mb_strtolower($text);
        $matches = 0;
        $titleMatch = false;
        $minQuality = 3;
        $totalQuality = 0;
        $anchorPosition = null;
        $anchorLength = 0;
        foreach ($words as $word) {
            $titleMatches = $this->wordMatches($lowerTitle, $word);
            $textMatches = $this->wordMatches($lowerText, $word);
            $quality = max($titleMatches['quality'], $textMatches['quality']);
            if (0 === $quality) {
                return;
            }
            $minQuality = min($minQuality, $quality);
            $totalQuality += $quality;
            $titleMatch = $titleMatch || $titleMatches['quality'] === $quality;
            $count = ($titleMatches['quality'] === $quality ? $titleMatches['count'] : 0)
                + ($textMatches['quality'] === $quality ? $textMatches['count'] : 0);
            $matches += 1 === $quality ? 1 : $count;
            if (null !== $textMatches['position'] && mb_strlen($word) > $anchorLength) {
                $anchorPosition = $textMatches['position'];
                $anchorLength = mb_strlen($word);
            }
        }
        if (str_contains($phrase, ' ') && false !== ($phrasePosition = mb_strpos($lowerText, $phrase))) {
            $anchorPosition = $phrasePosition;
            $anchorLength = mb_strlen($phrase);
        }
        $items[] = [
            'type' => $type,
            'id' => $id,
            'title' => $title,
            'snippet' => $this->snippet('' === $text ? $title : $text, $anchorPosition ?? 0, $anchorLength),
            'matches' => $matches,
            'publicUrl' => $url,
            '_minQuality' => $minQuality,
            '_quality' => $totalQuality,
            '_titleMatch' => $titleMatch,
            '_date' => $date,
        ];
    }

    private function wordMatches(string $text, string $word): array
    {
        $quality = 0;
        $count = 0;
        $firstPosition = null;
        $offset = 0;
        $length = mb_strlen($word);
        while (false !== ($position = mb_strpos($text, $word, $offset))) {
            $before = $position > 0 ? mb_substr($text, $position - 1, 1) : '';
            $after = mb_substr($text, $position + $length, 1);
            $startsWord = '' === $before || !preg_match('/^[\p{L}\p{N}\p{M}_]$/u', $before);
            $endsWord = '' === $after || !preg_match('/^[\p{L}\p{N}\p{M}_]$/u', $after);
            $current = !$startsWord ? 1 : ($endsWord ? 3 : 2);
            if ($current > $quality) {
                $quality = $current;
                $count = 0;
                $firstPosition = $position;
            }
            if ($current === $quality) {
                ++$count;
            }
            $offset = $position + $length;
        }

        return ['quality' => $quality, 'count' => $count, 'position' => $firstPosition];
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
