<?php

declare(strict_types=1);

namespace Workflow\Handlers;

use Atro\Core\Exceptions\NotFound;
use Atro\Core\Http\Response\JsonResponse;
use Atro\Core\Routing\Route;
use Atro\Handlers\AbstractHandler;
use Workflow\Core\TransitionAction;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(
    path: '/Action/{id}/workflowTransition',
    methods: ['POST'],
    summary: 'Execute workflow transition',
    description: 'Moves one record to the configured next stage through the standard record save pipeline.',
    tag: 'Action',
    requestBody: ['required' => true, 'content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => ['entityId' => ['type' => 'string']], 'required' => ['entityId']]]]],
    responses: [200 => ['description' => 'Execution result.']],
    skipActionHistory: true,
)]
class WorkflowTransitionHandler extends AbstractHandler
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $id = (string) $request->getAttribute('id');
        $body = $this->getRequestBody($request);
        $entityId = (string) ($body->entityId ?? '');
        if ($entityId === '') {
            throw new NotFound();
        }

        /** @var \Atro\Core\Container $container */
        $container = $this->container;

        return new JsonResponse((new TransitionAction($container))->transition($id, $entityId));
    }
}
