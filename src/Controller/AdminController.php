<?php

declare(strict_types=1);

namespace PayCom\Shopware\Controller;

use PayCom\Shopware\Vendor\Commerce\Api\Environment;
use PayCom\Shopware\Vendor\Commerce\Connect\ConnectException;
use PayCom\Shopware\Vendor\Commerce\Support\LockNotAcquired;
use PayCom\Shopware\Vendor\Commerce\Support\Money;
use PayCom\Shopware\Api\ClientFactory;
use PayCom\Shopware\ApplePay\DomainRegistration;
use PayCom\Shopware\Checkout\AccountMethodLists;
use PayCom\Shopware\Config\Credentials;
use PayCom\Shopware\Config\Deployment;
use PayCom\Shopware\Config\Settings;
use PayCom\Shopware\Connect\ConnectService;
use PayCom\Shopware\Connect\Notice;
use PayCom\Shopware\Order\LinkRepository;
use PayCom\Shopware\Order\OrderReader;
use PayCom\Shopware\Order\PaymentActionFailed;
use PayCom\Shopware\Order\PaymentReview;
use PayCom\Shopware\Order\Payments;
use PayCom\Shopware\Order\PaymentState;
use PayCom\Shopware\Support\Logger;
use Psr\Cache\CacheItemPoolInterface;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The administration's routes: Connect with Pay.com, keys and webhook secrets (write-only), the
 * account's payment methods (and Refresh), and the order page's Capture, Void, Refund, Accept and
 * Deny. Everything an action decides is read from Pay.com's API; nothing the browser sends but the
 * action and the amount.
 */
#[Route(defaults: ['_routeScope' => ['api']])]
class AdminController extends AbstractController
{
    public function __construct(
        private readonly ConnectService $connect,
        private readonly Credentials $credentials,
        private readonly Deployment $deployment,
        private readonly Payments $payments,
        private readonly PaymentReview $review,
        private readonly LinkRepository $links,
        private readonly OrderReader $orders,
        private readonly CacheItemPoolInterface $cache,
        private readonly DomainRegistration $applePay,
        private readonly Logger $logger,
        private readonly AccountMethodLists $methods,
        private readonly Settings $settings,
        private readonly ClientFactory $clients,
    ) {
    }

    #[Route(path: '/api/_action/pay-com/settings', name: 'api.action.pay-com.settings', defaults: ['_acl' => ['system_config:read']], methods: ['GET'])]
    public function settings(Request $request): JsonResponse
    {
        $scope = self::scope($request->query->get('salesChannelId'));

        return new JsonResponse([
            'connectAvailable' => $this->connect->connectAvailable(),
            'stack' => $this->deployment->stack()->name(),
            'https' => str_starts_with($this->deployment->publicUrl(), 'https://'),
            'site' => $this->deployment->siteKey(),
            'environments' => $this->connect->status($scope),
            'active' => $this->settings->environment($scope),
            // Why the checkout has no Pay.com (ClientFactory::noKeyReason()); the page words it in the admin's language.
            'noKeyReason' => $this->clients->noKeyReason($scope),
        ]);
    }

    /** "Your payment methods": each environment's list, when it was read, why the last read failed. */
    #[Route(path: '/api/_action/pay-com/payment-methods', name: 'api.action.pay-com.payment-methods', defaults: ['_acl' => ['system_config:read']], methods: ['GET'])]
    public function paymentMethods(Request $request): JsonResponse
    {
        $scope = self::scope($request->query->get('salesChannelId'));

        return new JsonResponse(['active' => $this->settings->environment($scope), 'environments' => $this->methods->status($scope)]);
    }

    /**
     * Refresh: read each environment's list again with its key, then update the payment methods, as
     * Connect does (the plugin's own write, whatever the admin may edit in Settings > Payment methods).
     */
    #[Route(path: '/api/_action/pay-com/payment-methods/refresh', name: 'api.action.pay-com.payment-methods.refresh', defaults: ['_acl' => ['system_config:update']], methods: ['POST'])]
    public function refreshPaymentMethods(Request $request): JsonResponse
    {
        $scope = self::scope($request->request->get('salesChannelId'));
        $read = $this->methods->refreshScope($scope, Context::createCLIContext());
        $failed = array_keys(array_filter($read, static fn (bool $ok): bool => !$ok));
        $notice = match (true) {
            // No environment has a key: connect, or enter one where Connect isn't available.
            $read === [] => new Notice('error', $this->connect->noKeyMessage()),
            $failed !== [] => new Notice('warning', \sprintf('The payment methods of %s could not be read. The last list is kept.', implode(', ', array_map([ConnectService::class, 'label'], $failed)))),
            default => new Notice('success', 'The payment methods were read from Pay.com.'),
        };

        return new JsonResponse($notice->toArray() + ['active' => $this->settings->environment($scope), 'environments' => $this->methods->status($scope)]);
    }

    #[Route(path: '/api/_action/pay-com/connect', name: 'api.action.pay-com.connect', defaults: ['_acl' => ['system_config:update']], methods: ['POST'])]
    public function startConnect(Request $request, Context $context): JsonResponse
    {
        $source = $context->getSource();
        $userId = $source instanceof AdminApiSource ? (string) $source->getUserId() : '';
        if ($userId === '') {
            return new JsonResponse(['error' => 'Only an administrator can connect.'], Response::HTTP_FORBIDDEN);
        }

        try {
            return new JsonResponse(['url' => $this->connect->start(self::scope($request->request->get('salesChannelId')), $userId)]);
        } catch (ConnectException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Pay.com sends the admin's browser back here. It carries no admin token: the one-time state the
     * admin was given authenticates it, and the keys come server to server.
     */
    #[Route(path: '/api/pay-com/connect/return', name: 'api.pay-com.connect.return', defaults: ['auth_required' => false], methods: ['GET'])]
    public function connectReturn(Request $request): RedirectResponse
    {
        $notice = $this->connect->finish($request->query->all());

        return new RedirectResponse($this->adminUrl($this->rememberNotice($notice)));
    }

    #[Route(path: '/api/_action/pay-com/notice/{id}', name: 'api.action.pay-com.notice', defaults: ['_acl' => ['system_config:read']], methods: ['GET'])]
    public function notice(string $id): JsonResponse
    {
        $item = $this->cache->getItem('pay_com_notice_' . hash('sha256', $id));
        $notice = $item->isHit() ? $item->get() : null;
        $this->cache->deleteItem($item->getKey());

        return new JsonResponse(\is_array($notice) ? $notice : ['type' => 'info', 'message' => '']);
    }

    #[Route(path: '/api/_action/pay-com/disconnect', name: 'api.action.pay-com.disconnect', defaults: ['_acl' => ['system_config:update']], methods: ['POST'])]
    public function disconnect(Request $request): JsonResponse
    {
        return new JsonResponse($this->connect->disconnect((string) $request->request->get('environment'), self::scope($request->request->get('salesChannelId')))->toArray());
    }

    #[Route(path: '/api/_action/pay-com/key', name: 'api.action.pay-com.key', defaults: ['_acl' => ['system_config:update']], methods: ['POST'])]
    public function saveKey(Request $request): JsonResponse
    {
        return new JsonResponse($this->connect->saveManualKey(
            (string) $request->request->get('environment'),
            self::scope($request->request->get('salesChannelId')),
            (string) $request->request->get('apiKey')
        )->toArray());
    }

    #[Route(path: '/api/_action/pay-com/webhook-secret', name: 'api.action.pay-com.webhook-secret', defaults: ['_acl' => ['system_config:update']], methods: ['POST'])]
    public function saveWebhookSecret(Request $request): JsonResponse
    {
        $environment = (string) $request->request->get('environment');
        $secret = trim((string) $request->request->get('secret'));
        if (!Environment::isValid($environment) || $secret === '') {
            return new JsonResponse((new Notice('error', 'Enter the endpoint\'s signing secret.'))->toArray(), Response::HTTP_BAD_REQUEST);
        }
        $this->credentials->saveWebhookSecret($environment, $secret, self::scope($request->request->get('salesChannelId')));

        return new JsonResponse((new Notice('success', 'The webhook signing secret was saved.'))->toArray());
    }

    #[Route(path: '/api/_action/pay-com/apple-pay', name: 'api.action.pay-com.apple-pay', defaults: ['_acl' => ['system_config:read']], methods: ['GET'])]
    public function applePay(Request $request, Context $context): JsonResponse
    {
        return new JsonResponse($this->applePay->status(self::scope($request->query->get('salesChannelId')), $context));
    }

    #[Route(path: '/api/_action/pay-com/apple-pay/register', name: 'api.action.pay-com.apple-pay.register', defaults: ['_acl' => ['system_config:update']], methods: ['POST'])]
    public function registerApplePay(Request $request, Context $context): JsonResponse
    {
        return new JsonResponse($this->applePay->register(
            self::scope($request->request->get('salesChannelId')),
            (string) $request->request->get('environment'),
            $context
        )->toArray());
    }

    #[Route(path: '/api/_action/pay-com/order/{orderId}', name: 'api.action.pay-com.order', defaults: ['_acl' => ['order:read']], methods: ['GET'])]
    public function order(string $orderId, Context $context): JsonResponse
    {
        $link = Uuid::isValid($orderId) ? $this->links->forOrder($orderId, $context) : null;
        $order = $link !== null ? $this->orders->find($orderId, $context) : null;
        if ($link === null || $order === null) {
            return new JsonResponse(['payCom' => false]);
        }
        $currency = OrderReader::currency($order);
        $total = Payments::charged($link, $order);
        $refunded = $link->refundedAmount();
        $state = (string) $link->getPaymentState();
        $hold = str_starts_with((string) $link->getPaymentId(), 'hld_');

        return new JsonResponse([
            'payCom' => true,
            'paymentState' => $state === PaymentState::PENDING && $link->getInProgressSince() !== null ? 'in_progress' : $state,
            'environment' => $link->getEnvironment(),
            'sessionId' => $link->getSessionId(),
            'paymentId' => $link->getPaymentId() ?? $link->getReviewPaymentId(),
            'captureChargeId' => $link->getCaptureChargeId(),
            'reference' => $link->getReference(),
            'reviewReason' => $link->getReviewReason(),
            'currency' => strtoupper($currency),
            'total' => Money::fromMinorUnits($total, $currency),
            'refunded' => Money::fromMinorUnits($refunded, $currency),
            'refundable' => Money::fromMinorUnits(max(0, $total - $refunded), $currency),
            'refunds' => $link->getRefunds(),
            'notes' => array_reverse($link->getNotes()),
            'actions' => [
                'capture' => $state === PaymentState::AUTHORIZED && $hold,
                'void' => $state === PaymentState::AUTHORIZED && $hold,
                'refund' => \in_array($state, [PaymentState::PAID, PaymentState::REFUNDED], true) && $refunded < $total,
                'accept' => $state === PaymentState::ON_HOLD,
                'deny' => $state === PaymentState::ON_HOLD,
            ],
        ]);
    }

    #[Route(path: '/api/_action/pay-com/order/{orderId}/{action}', name: 'api.action.pay-com.order.action', requirements: ['action' => 'capture|void|refund|accept|deny'], defaults: ['_acl' => ['order:update']], methods: ['POST'])]
    public function orderAction(string $orderId, string $action, Request $request, Context $context): JsonResponse
    {
        if (!Uuid::isValid($orderId)) {
            return new JsonResponse(['error' => 'Unknown order.'], Response::HTTP_NOT_FOUND);
        }

        try {
            $message = match ($action) {
                'capture' => $this->payments->capture($orderId, $context)->message,
                'void' => $this->payments->void($orderId, $context)->message,
                'refund' => $this->refund($orderId, $request, $context),
                'accept' => $this->review->accept($orderId, $context),
                'deny' => $this->review->deny($orderId, $context),
            };
        } catch (PaymentActionFailed $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        } catch (LockNotAcquired) {
            return new JsonResponse(['error' => 'Another action on this order\'s payment is running. Try again in a moment.'], Response::HTTP_CONFLICT);
        } catch (\Throwable $e) {
            $this->logger->error('Pay.com order action failed', ['order_id' => $orderId, 'action' => $action, 'error' => $e->getMessage()]);

            return new JsonResponse(['error' => 'The action failed. See the Pay.com log.'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return new JsonResponse(['message' => $message]);
    }

    private function refund(string $orderId, Request $request, Context $context): string
    {
        $order = $this->orders->find($orderId, $context);
        $raw = trim((string) $request->request->get('amount', ''));
        $amount = null;
        if ($raw !== '' && $order !== null) {
            try {
                $amount = Money::toMinorUnits($raw, OrderReader::currency($order));
            } catch (\InvalidArgumentException) {
                throw new PaymentActionFailed('Enter the amount to refund, for example 12.50.');
            }
        }
        $refund = $this->payments->refund($orderId, $amount, $context);

        return ($refund['pending'] ? 'Refund pending at the bank (' : 'Refunded (') . $refund['id'] . ').';
    }

    private function rememberNotice(Notice $notice): string
    {
        $id = Uuid::randomHex();
        $item = $this->cache->getItem('pay_com_notice_' . hash('sha256', $id));
        $item->set($notice->toArray());
        $item->expiresAfter(600);
        $this->cache->save($item);

        return $id;
    }

    private function adminUrl(string $noticeId): string
    {
        try {
            $admin = $this->generateUrl('administration.index', [], UrlGeneratorInterface::ABSOLUTE_URL);
        } catch (\Throwable) {
            $admin = $this->deployment->appUrl() . '/admin';
        }

        return rtrim($admin, '/') . '#/pay/com/settings/index?notice=' . $noticeId;
    }

    private static function scope(mixed $salesChannelId): ?string
    {
        return \is_string($salesChannelId) && Uuid::isValid($salesChannelId) ? $salesChannelId : null;
    }
}
