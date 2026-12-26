<?php

declare(strict_types=1);

namespace OERManager\Controller\Site;

use Laminas\Mvc\Controller\AbstractActionController;
use OERManager\Service\Usage\UsageCounter;

/**
 * Receives the notice of `asset/js/usage.js` (TASK-112, ADR-0051). Public, and
 * it always answers the same, so it tells nobody whether an item exists.
 */
class UsageController extends AbstractActionController
{
    public const ROUTE = 'oer-manager-usage';

    public function __construct(private readonly UsageCounter $counter)
    {
    }

    public function indexAction()
    {
        $request = $this->getRequest();
        $site = $request->getHeader('Sec-Fetch-Site');
        // Another site's page cannot add uses. A browser without the header is let through.
        if ($request->isPost() && (!$site || 'same-origin' === $site->getFieldValue())) {
            $this->counter->add(
                (string) $this->params()->fromPost('kind'),
                (int) $this->params()->fromPost('id'),
                $this->identity()
            );
        }
        $response = $this->getResponse();
        $response->setStatusCode(204);
        return $response;
    }
}
