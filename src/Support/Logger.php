<?php

declare(strict_types=1);

namespace PayCom\Shopware\Support;

use PayCom\Shopware\Vendor\Commerce\Support\Logger as CoreLogger;
use PayCom\Shopware\Vendor\Commerce\Support\RedactingLogger;
use PayCom\Shopware\Config\Settings;
use Psr\Log\LoggerInterface;

/**
 * commerce-core's Logger on the plugin's own Monolog channel (var/log/pay_com_<env>-<date>.log), through
 * commerce-core's RedactingLogger, so card data, pm_ ids, secrets and tokens never reach a log. Info lines
 * only with the Debug log setting on; warnings and errors always.
 */
class Logger implements CoreLogger
{
    private CoreLogger $redacting;

    public function __construct(private readonly LoggerInterface $logger, private readonly Settings $settings)
    {
        $this->redacting = new RedactingLogger(new class($logger) implements CoreLogger {
            public function __construct(private readonly LoggerInterface $logger)
            {
            }

            public function info(string $message, array $context = []): void
            {
                $this->logger->info($message, $context);
            }

            public function warning(string $message, array $context = []): void
            {
                $this->logger->warning($message, $context);
            }

            public function error(string $message, array $context = []): void
            {
                $this->logger->error($message, $context);
            }
        });
    }

    public function info(string $message, array $context = []): void
    {
        try {
            $debug = $this->settings->debug();
        } catch (\Throwable) {
            $debug = false;
        }
        if ($debug) {
            $this->redacting->info($message, $context);
        }
    }

    public function warning(string $message, array $context = []): void
    {
        $this->redacting->warning($message, $context);
    }

    public function error(string $message, array $context = []): void
    {
        $this->redacting->error($message, $context);
    }
}
