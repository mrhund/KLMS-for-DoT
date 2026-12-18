<?php

namespace App\Mcp;

use App\Entity\Setting;
use App\Repository\SettingRepository;
use App\Service\SettingService;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use Symfony\Bundle\SecurityBundle\Security;

final class SettingTools
{
    public function __construct(
        private readonly Security $security,
        private readonly SettingService $settings,
        private readonly SettingRepository $repository,
    ) {
    }

    #[McpTool(name: 'setting_list', description: 'List configured website setting keys and values. Types are string, html, url, file, bool, int and money; file values are asset paths, and money values use cents. Values longer than 200 characters are truncated.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function list(?string $group = null, ?string $query = null): array
    {
        $this->requirePermission();
        $stored = [];
        foreach ($this->repository->findAll() as $setting) {
            $stored[$setting->getKey()] = $setting;
        }
        $items = [];
        foreach (SettingService::getKeys() as $key) {
            $item = $this->describe($key, $stored[$key] ?? null);
            if (null !== $group && $item['group'] !== $group) {
                continue;
            }
            if (null !== $query && !str_contains(mb_strtolower($key.' '.$item['description']), mb_strtolower($query))) {
                continue;
            }
            $value = $item['value'];
            $item['valueTruncated'] = is_string($value) && mb_strlen($value) > 200;
            if ($item['valueTruncated']) {
                $item['value'] = mb_substr($value, 0, 200);
            }
            $items[] = $item;
        }

        return ['items' => $items, 'total' => count($items)];
    }

    #[McpTool(name: 'setting_get', description: 'Get the full value and metadata of a website setting by key.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function get(string $key): array
    {
        $this->requirePermission();
        if (!in_array($key, SettingService::getKeys(), true)) {
            throw new ToolCallException(json_encode(['error' => [
                'code' => 'not_found',
                'message' => 'Setting not found.',
                'details' => new \stdClass(),
            ]], JSON_THROW_ON_ERROR));
        }

        return $this->describe($key, $this->repository->findByKey($key)) + [
            'defaultValue' => SettingService::getDefaultValue($key),
        ];
    }

    private function describe(string $key, ?Setting $setting): array
    {
        return [
            'key' => $key,
            'description' => SettingService::getDescription($key),
            'group' => explode('.', $key, 2)[0],
            'type' => SettingService::getType($key)?->value,
            'value' => $this->settings->get($key),
            'lastModified' => null === $setting?->getLastModified() ? null : \DateTimeImmutable::createFromInterface($setting->getLastModified())
                ->setTimezone(new \DateTimeZone('Europe/Vienna'))->format(\DateTimeInterface::ATOM),
        ];
    }

    private function requirePermission(): void
    {
        if (!$this->security->isGranted('ROLE_ADMIN_CONTENT')) {
            throw new ToolCallException(json_encode(['error' => [
                'code' => 'forbidden',
                'message' => 'You do not have permission to use this tool.',
                'details' => new \stdClass(),
            ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        }
    }
}
