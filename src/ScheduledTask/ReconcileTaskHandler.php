<?php

declare(strict_types=1);

namespace PayCom\Shopware\ScheduledTask;

use PayCom\Shopware\Checkout\CartSessionStore;
use PayCom\Shopware\Order\Reconciler;
use PayCom\Shopware\Webhook\EventQueue;
use PayCom\Shopware\Webhook\ProcessWebhookEvent;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskCollection;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskHandler;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler(handles: ReconcileTask::class)]
class ReconcileTaskHandler extends ScheduledTaskHandler
{
    /**
     * @param EntityRepository<ScheduledTaskCollection> $scheduledTaskRepository
     */
    public function __construct(
        EntityRepository $scheduledTaskRepository,
        LoggerInterface $exceptionLogger,
        private readonly Reconciler $reconciler,
        private readonly EventQueue $events,
        private readonly CartSessionStore $carts,
        private readonly MessageBusInterface $bus,
    ) {
        parent::__construct($scheduledTaskRepository, $exceptionLogger);
    }

    public function run(): void
    {
        $this->reconciler->run();
        // Events whose message was lost (a worker restarted): processed again, once each.
        foreach ($this->events->overdue(600, 100) as $id) {
            $this->bus->dispatch(new ProcessWebhookEvent($id));
        }
        $this->events->purge();
        $this->carts->purge(new \DateTimeImmutable('-2 days'));
    }
}
