<?php

declare(strict_types=1);

namespace PayCom\Shopware\Storefront\Controller;

use PayCom\Shopware\Api\ClientFactory;
use PayCom\Shopware\ApplePay\DomainAssociation;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * /.well-known/apple-developer-merchantid-domain-association on the storefront's domain, while
 * Pay.com is available for its sales channel. A real file at that path in public/ wins: the web
 * server serves it before Shopware runs.
 */
#[Route(defaults: ['_routeScope' => ['storefront']])]
class ApplePayController extends StorefrontController
{
    public function __construct(private readonly DomainAssociation $file, private readonly ClientFactory $clients)
    {
    }

    #[Route(path: '/.well-known/apple-developer-merchantid-domain-association', name: 'frontend.pay-com.apple-pay.association', methods: ['GET'])]
    public function association(SalesChannelContext $context): Response
    {
        if (!$this->clients->available($context->getSalesChannelId())) {
            return new Response('Not found', Response::HTTP_NOT_FOUND, ['Content-Type' => 'text/plain']);
        }

        return new Response($this->file->content($context->getSalesChannelId()), Response::HTTP_OK, [
            'Content-Type' => 'text/plain',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }
}
