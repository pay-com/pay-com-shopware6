<?php

declare(strict_types=1);

namespace PayCom\Shopware\ApplePay;

use PayCom\Shopware\Vendor\Commerce\Api\ApiException;
use PayCom\Shopware\Vendor\Commerce\Api\Environment;
use PayCom\Shopware\Vendor\Commerce\Api\TransportException;
use PayCom\Shopware\Vendor\Commerce\Support\Redact;
use PayCom\Shopware\Api\ClientFactory;
use PayCom\Shopware\Config\Credentials;
use PayCom\Shopware\Connect\ConnectService;
use PayCom\Shopware\Connect\Notice;
use Psr\Cache\CacheItemPoolInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;

/**
 * Apple Pay on the web runs only on domains Apple verified for Pay.com's merchant: the settings page
 * shows the sales channel's domain and, for each environment with a key, whether Pay.com has it
 * (GET /payment_method_domains, cached ten minutes), and registers it
 * (POST /payment_method_domains/register: Pay.com has Apple fetch the file; a failure shows Apple's
 * reason). Sandbox and live are registered separately, each with its own key.
 */
class DomainRegistration
{
    /**
     * @param EntityRepository<SalesChannelDomainCollection> $domainRepository
     */
    public function __construct(
        private readonly ClientFactory $clients,
        private readonly Credentials $credentials,
        private readonly EntityRepository $domainRepository,
        private readonly CacheItemPoolInterface $cache,
    ) {
    }

    /**
     * @return array{domain: ?string, environments: array<string, array<string, mixed>>, warnings: list<string>}
     */
    public function status(?string $salesChannelId, Context $context): array
    {
        [$domain, $warnings] = $this->domain($salesChannelId, $context);
        $environments = [];
        foreach (Environment::ALL as $environment) {
            $hasKey = $this->credentials->get($environment, Credentials::API_KEY, $salesChannelId) !== '';
            $state = ['label' => ConnectService::label($environment), 'canRegister' => $hasKey && $domain !== null, 'registered' => false, 'error' => null];
            if ($hasKey && $domain !== null) {
                $item = $this->cache->getItem($this->cacheKey($environment, $salesChannelId));
                if (!$item->isHit()) {
                    try {
                        $item->set(['domains' => $this->clients->forEnvironment($environment, $salesChannelId)->listPaymentMethodDomains()]);
                    } catch (ApiException|TransportException $e) {
                        $item->set(['error' => Redact::text($e->getMessage())]);
                    }
                    $item->expiresAfter(600);
                    $this->cache->save($item);
                }
                $known = $item->get();
                $state['registered'] = \is_array($known) && \in_array($domain, (array) ($known['domains'] ?? []), true);
                $state['error'] = \is_array($known) ? ($known['lastError'] ?? $known['error'] ?? null) : null;
            }
            $environments[$environment] = $state;
        }

        return ['domain' => $domain, 'environments' => $environments, 'warnings' => $warnings];
    }

    public function register(?string $salesChannelId, string $environment, Context $context): Notice
    {
        [$domain] = $this->domain($salesChannelId, $context);
        if ($domain === null || !Environment::isValid($environment)) {
            return new Notice('error', 'This sales channel has no HTTPS domain at the root of its host to register.');
        }
        $item = $this->cache->getItem($this->cacheKey($environment, $salesChannelId));

        try {
            $this->clients->forEnvironment($environment, $salesChannelId)->registerPaymentMethodDomains([$domain], 'pay-com-domain-' . Uuid::randomHex());
        } catch (ApiException|TransportException $e) {
            $reason = $e instanceof ApiException && $e->details() !== [] ? json_encode($e->details()) : $e->getMessage();
            $item->set(['domains' => [], 'lastError' => Redact::text((string) $reason)]);
            $item->expiresAfter(600);
            $this->cache->save($item);

            return new Notice('error', 'Pay.com could not register ' . $domain . ': ' . Redact::text((string) $reason));
        }
        $this->cache->deleteItem($item->getKey());

        return new Notice('success', \sprintf('%s is registered for Apple Pay (%s).', $domain, strtolower(ConnectService::label($environment))));
    }

    /**
     * The sales channel's HTTPS domain at the root of its host: Apple fetches the file there only.
     *
     * @return array{?string, list<string>}
     */
    private function domain(?string $salesChannelId, Context $context): array
    {
        $criteria = new Criteria();
        if ($salesChannelId !== null) {
            $criteria->addFilter(new \Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter('salesChannelId', $salesChannelId));
        }
        $warnings = [];
        $domains = $this->domainRepository->search($criteria, $context)->getEntities();
        foreach ($domains as $entity) {
            if (!$entity instanceof SalesChannelDomainEntity) {
                continue;
            }
            $url = $entity->getUrl();
            $host = strtolower((string) parse_url($url, \PHP_URL_HOST));
            if (!str_starts_with($url, 'https://')) {
                $warnings[] = $url . ' is not on HTTPS: Apple Pay needs it.';
                continue;
            }
            if (trim((string) parse_url($url, \PHP_URL_PATH), '/') !== '') {
                $warnings[] = $url . ' has a path: Apple fetches the file only at the root of the domain.';
                continue;
            }

            return [$host, $warnings];
        }

        return [null, $warnings];
    }

    private function cacheKey(string $environment, ?string $salesChannelId): string
    {
        return 'pay_com_apple_pay_domains_' . hash('sha256', $environment . '|' . ($salesChannelId ?? 'all') . '|' . $this->credentials->hint($environment, Credentials::API_KEY, $salesChannelId));
    }
}
