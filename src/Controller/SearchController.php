<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Controller;

use App\Configuration\Category;
use App\Configuration\Settings;
use App\Http\QueryParameters;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Tidkula\Core\Api\Browse\BrowseApi;
use Tidkula\Core\Api\Browse\BrowseOrder;
use Tidkula\Core\Api\Browse\BrowseRequest;

final class SearchController extends AbstractController
{
    public function __construct(
        private readonly BrowseApi $browse,
        private readonly Settings $settings,
        private readonly QueryParameters $queries,
    ) {}

    #[Route('/', name: 'tidkula_home', methods: ['GET'])]
    public function home(Request $request): Response
    {
        return $this->form($request, true);
    }

    #[Route('/search/', name: 'tidkula_search', methods: ['GET'])]
    public function search(Request $request): Response
    {
        return $this->form($request, false);
    }

    private function form(Request $request, bool $home): Response
    {
        $filters = $this->queries->parse($request, ['q', 'type', 'from', 'to', 'location', 'publisher', 'page']);
        $category = $this->category($filters['type'] ?? null);
        $page = null;
        $query = new BrowseRequest(
            window: $this->queries->window($filters, true),
            order: BrowseOrder::Date,
            structure: $category?->structure,
            type: $category?->type,
            excludedTypes: $category->excluded ?? [],
            publisher: $filters['publisher'] ?? null,
            q: $filters['q'] ?? '',
            location: $filters['location'] ?? '',
            from: $filters['from'] ?? null,
            to: $filters['to'] ?? null,
            timezone: $this->settings->timezone,
            pastAfterDays: $this->settings->pastAfterDays,
            includePublications: true,
        );
        if (!$home && [] !== array_diff_key($filters, ['page' => true])) {
            $page = $this->browse->page($query);
        }
        // An empty search performs no Core read. Publisher choices load from the paged directory on demand.
        $publishers = [];
        $ids = isset($filters['publisher']) ? [$filters['publisher']] : [];
        foreach ($page->items ?? [] as $item) {
            if (null !== $item->publication) {
                $ids[] = $item->publication->publisher;
            }
        }
        foreach (array_unique($ids) as $id) {
            $publisher = $this->browse->publisher($id);
            if (null !== $publisher) {
                $publishers[] = $publisher;
            }
        }
        return $this->render('search/index.html.twig', ['home' => $home, 'filters' => $filters,
            'results' => $page, 'publishers' => $publishers, 'category' => $category]);
    }

    private function category(?string $slug): ?Category
    {
        if (null === $slug) {
            return null;
        }
        return $this->settings->category($slug) ?? throw new BadRequestHttpException();
    }
}
