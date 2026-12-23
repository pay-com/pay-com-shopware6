<?php

declare(strict_types=1);

namespace PayCom\Shopware\Order;

use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionDefinition;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Content\Flow\Dispatching\Action\SendMailAction;
use Shopware\Core\Content\MailTemplate\Subscriber\MailSendSubscriberConfig;
use Shopware\Core\Framework\Context;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineTransition\StateMachineTransitionEntity;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\System\StateMachine\Transition;

/**
 * Moves an order transaction to a state by whatever transition Shopware offers from where it is, read
 * from the state machine at run time: the action names differ between Shopware 6.6 and 6.7 (pay /
 * paid, do_pay / process), and shops may add transitions. When no transition leads there directly
 * and the caller allows it, the transaction is reopened first (failed or cancelled, then paid: a late
 * payment the shop takes).
 *
 * The transitions run in the system scope: the money moved at Pay.com already, so the order must
 * follow, also for an admin user whose role has the plugin's privilege but not Shopware's own for
 * order transactions. Who may start an action is checked before, by its route's ACL.
 */
class TransactionStates
{
    /** On the context of the plugin's own transitions, so its listeners know them from a person's. */
    public const OWN = 'pay-com-transition';

    public function __construct(private readonly StateMachineRegistry $stateMachines)
    {
    }

    public function current(string $transactionId, Context $context): ?string
    {
        foreach ($this->transitions($transactionId, $context) as $transition) {
            $from = $transition->getFromStateMachineState()?->getTechnicalName();
            if ($from !== null) {
                return $from;
            }
        }

        return null;
    }

    /**
     * @return bool whether the transaction is in $target now.
     */
    public function moveTo(string $transactionId, string $target, Context $context, bool $allowReopen = false, ?string $current = null): bool
    {
        for ($step = 0; $step < 3; ++$step) {
            if ($current === $target) {
                return true;
            }
            $transitions = $this->transitions($transactionId, $context);
            $direct = self::leadingTo($transitions, $target);
            if ($direct !== null) {
                $this->apply($transactionId, $direct->getActionName(), $context);

                return true;
            }
            $reopen = self::leadingTo($transitions, OrderTransactionStates::STATE_OPEN);
            if (!$allowReopen || $reopen === null) {
                return false;
            }
            $this->apply($transactionId, $reopen->getActionName(), $context);
            $current = OrderTransactionStates::STATE_OPEN;
        }

        return false;
    }

    /** As moveTo(), without the mails Shopware's flows would send the customer for the new state. */
    public function moveSilently(string $transactionId, string $target, Context $context, ?string $current = null): bool
    {
        $before = $context->getExtension(SendMailAction::MAIL_CONFIG_EXTENSION);
        $context->addExtension(SendMailAction::MAIL_CONFIG_EXTENSION, new MailSendSubscriberConfig(true));

        try {
            return $this->moveTo($transactionId, $target, $context, true, $current);
        } finally {
            $context->removeExtension(SendMailAction::MAIL_CONFIG_EXTENSION);
            if ($before !== null) {
                $context->addExtension(SendMailAction::MAIL_CONFIG_EXTENSION, $before);
            }
        }
    }

    private function apply(string $transactionId, string $action, Context $context): void
    {
        $context->scope(Context::SYSTEM_SCOPE, function (Context $context) use ($transactionId, $action): void {
            $context->state(function (Context $context) use ($transactionId, $action): void {
                $this->stateMachines->transition(
                    new Transition(OrderTransactionDefinition::ENTITY_NAME, $transactionId, $action, 'stateId'),
                    $context
                );
            }, self::OWN);
        });
    }

    /**
     * @return list<StateMachineTransitionEntity>
     */
    private function transitions(string $transactionId, Context $context): array
    {
        return array_values($this->stateMachines->getAvailableTransitions(
            OrderTransactionDefinition::ENTITY_NAME,
            $transactionId,
            'stateId',
            $context
        ));
    }

    /**
     * @param list<StateMachineTransitionEntity> $transitions
     */
    private static function leadingTo(array $transitions, string $state): ?StateMachineTransitionEntity
    {
        foreach ($transitions as $transition) {
            if ($transition->getToStateMachineState()?->getTechnicalName() === $state) {
                return $transition;
            }
        }

        return null;
    }
}
