<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Controller;

use App\Configuration\Settings;
use App\Http\QueryParameters;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class PageController extends AbstractController
{
    public function __construct(
        private readonly Settings $settings,
        private readonly LoggerInterface $logger,
        private readonly QueryParameters $queries,
    ) {}
    #[Route('/about/', name: 'tidkula_about', methods: ['GET'])]
    public function about(Request $request): Response
    {
        $this->queries->parse($request, []);
        return $this->render('page/about.html.twig');
    }

    #[Route('/imprint/', name: 'tidkula_imprint', methods: ['GET'])]
    public function imprint(Request $request): Response
    {
        $this->queries->parse($request, []);
        $imprint = null;
        if (null !== $this->settings->imprintFile && is_file($this->settings->imprintFile) && is_readable($this->settings->imprintFile)) {
            $content = @file_get_contents($this->settings->imprintFile);
            if (false !== $content) {
                $imprint = $content;
            }
        }
        if (null === $imprint) {
            $this->logger->warning('Operator imprint file is not available.');
        }
        return $this->render('page/imprint.html.twig', ['imprint' => $imprint]);
    }
}
