<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Controller;

use App\Configuration\Settings;
use App\Http\QueryParameters;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Tidkula\Core\Api\Browse\BrowseApi;
use Tidkula\Core\Api\Browse\BrowseOrder;
use Tidkula\Core\Api\Browse\BrowseRequest;
use Tidkula\Core\Api\Browse\PageWindow;
use Tidkula\Core\Api\Publication\Structure;
use Tidkula\Core\Api\Source\SourceApi;

final class PublisherController extends AbstractController
{
    public function __construct(
        private readonly BrowseApi $browse,
        private readonly Settings $settings,
        private readonly QueryParameters $queries,
    ) {}

    #[Route('/publishers/', name: 'tidkula_publishers', methods: ['GET'])]
    public function publishers(Request $request): Response
    {
        $filters = $this->queries->parse($request, ['sort', 'page']);
        $sort = $this->queries->order($filters['sort'] ?? 'name');
        if (BrowseOrder::Date === $sort) {
            throw new BadRequestHttpException();
        }
        return $this->render('publisher/index.html.twig', ['result' => $this->browse->publishers($this->queries->window($filters), BrowseOrder::NameDescending === $sort),
            'filters' => $filters, 'sort' => $sort->value]);
    }

    #[Route('/publisher/', name: 'tidkula_publisher', methods: ['GET'])]
    public function publisher(Request $request): Response
    {
        $filters = $this->queries->parse($request, ['id']);
        if (!isset($filters['id'])) {
            throw new BadRequestHttpException();
        }
        $publisher = $this->browse->publisher($filters['id']);
        if (null === $publisher) {
            throw new NotFoundHttpException();
        }
        $collections = $this->browse->page(new BrowseRequest(window: new PageWindow(1, $this->settings->publisherEntries, 1), structure: Structure::Collection, publisher: $publisher->publisher));
        $entries = $this->browse->page(new BrowseRequest(
            window: new PageWindow(1, $this->settings->publisherEntries, 1),
            order: BrowseOrder::Date,
            structure: Structure::Entry,
            publisher: $publisher->publisher,
            hidePast: $this->settings->hidePast,
            pastAfterDays: $this->settings->pastAfterDays,
            timezone: $this->settings->timezone,
        ));
        return $this->render('publisher/detail.html.twig', ['publisher' => $publisher, 'collections' => $collections, 'entries' => $entries]);
    }

    #[Route('/sources/', name: 'tidkula_sources', methods: ['GET'])]
    public function sources(Request $request, SourceApi $sources): Response
    {
        $this->queries->parse($request, []);
        return $this->render('publisher/sources.html.twig', ['sources' => $sources->list()]);
    }
}
