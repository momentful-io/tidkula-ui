<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Configuration;

use App\Http\SecurityPolicy;
use DateInvalidTimeZoneException;
use DateTimeZone;
use InvalidArgumentException;
use Tidkula\Core\Api\Browse\PageWindow;
use Tidkula\Core\Api\Publication\Structure;

final readonly class Settings
{
    /** @var list<Category> */
    public array $categories;
    public SecurityPolicy $securityPolicy;
    /** @param list<array{slug:string,label:string,description:string,structure:string,type:string,excluded?:list<string>,singularLabel?:string,browseLabel?:string,emptyMessage?:string}> $categories */
    public function __construct(
        public int $searchPerPage = 20,
        public int $searchMaxPages = 50,
        public int $listPerPage = 100,
        public int $listMaxPages = 100,
        public int $descriptionLength = 160,
        public bool $hidePast = true,
        public int $pastAfterDays = 1,
        public int $publisherEntries = 50,
        public string $timezone = 'UTC',
        public ?string $imprintFile = null,
        array $categories = [],
        string $contentSecurityPolicy = SecurityPolicy::DEFAULT_CONTENT_SECURITY_POLICY,
        int $hstsMaxAgeSeconds = SecurityPolicy::DEFAULT_HSTS_MAX_AGE_SECONDS,
    ) {
        $this->securityPolicy = new SecurityPolicy($contentSecurityPolicy, $hstsMaxAgeSeconds);
        new PageWindow(1, $searchPerPage, $searchMaxPages);
        new PageWindow(1, $listPerPage, $listMaxPages);
        if (!in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw new InvalidArgumentException('Invalid Tidkula UI timezone.');
        }
        try {
            new DateTimeZone($timezone);
        } catch (DateInvalidTimeZoneException) {
            throw new InvalidArgumentException('Invalid Tidkula UI timezone.');
        }
        if ($searchPerPage > 100 || $descriptionLength < 1 || $descriptionLength > 2000
            || $pastAfterDays < 0 || $pastAfterDays > 365000 || $publisherEntries < 1
            || $publisherEntries > $listPerPage
            || (null !== $imprintFile && !str_starts_with($imprintFile, '/'))) {
            throw new InvalidArgumentException('Invalid Tidkula UI settings.');
        }
        $mapped = array_map(static fn(array $definition): Category => new Category(...$definition), $categories);
        if (count(array_unique(array_map(static fn(Category $category): string => $category->slug, $mapped))) !== count($mapped)) {
            throw new InvalidArgumentException('Category slugs must be unique.');
        }
        $this->categories = $mapped;
    }
    public function category(string $slug): ?Category
    {
        foreach ($this->categories as $category) {
            if ($category->slug === $slug) {
                return $category;
            }
        }
        return null;
    }
    /** @param list<string> $types */
    public function categoryLabel(Structure $structure, array $types): string
    {
        $matches = array_values(array_filter($this->categories, static fn(Category $category): bool
            => $category->structure === $structure && in_array($category->type, $types, true)
                && [] === array_intersect($category->excluded, $types)));
        return 1 === count($matches) ? ($matches[0]->singularLabel ?? $matches[0]->label)
            : 'publication.structure.' . $structure->value;
    }
    public function typeLabel(string $type): string
    {
        foreach ($this->categories as $category) {
            if ($type === $category->type) {
                return $category->singularLabel ?? $category->label;
            }
        }
        $parts = preg_split('~[/#:]~', rtrim($type, '/#:'));
        return false === $parts ? $type : (end($parts) ?: $type);
    }
}
