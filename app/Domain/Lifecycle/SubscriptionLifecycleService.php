<?php

namespace App\Domain\Lifecycle;

use App\Domain\Mail\MailPolicy;
use App\Domain\Mail\OwnerAlertSender;
use App\Mail\PlanCancelledMail;
use App\Mail\Support\CampaignMailer;
use App\Models\InstallmentPlan;
use App\Models\MerchantMailSettings;
use App\Models\Shop;
use App\Modules\PayPlusShopifyInstallments\Enums\PlanStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Subscription lifecycle (the non-money-moving operations): PAUSE, RESUME, CANCEL.
 *
 * Every operation re-reads the plan under a row lock inside a transaction and uses
 * the GUARDED state machine (InstallmentPlan::transitionTo) — which is the ONLY legal
 * mutation path for `status` and which writes the Timeline (activity_events) audit row
 * itself. An illegal move (e.g. cancelling a completed plan) throws
 * IllegalTransitionException; the caller surfaces it.
 *
 * Tenant-safe: the plan is BelongsToShop-scoped, so the lookup only ever resolves the
 * bound shop's plan. Money law: NOTHING here charges or refunds — pause/resume only
 * move state + the clock; cancel additionally stops the scheduler and emails the
 * customer (best-effort). Refunds + out-of-schedule charges live in their own services.
 */
final class SubscriptionLifecycleService
{
    /** active → paused. The scheduler's due-query excludes paused plans, so no charge fires. */
    public function pause(InstallmentPlan $plan, ?string $reason = null): InstallmentPlan
    {
        return DB::transaction(function () use ($plan, $reason): InstallmentPlan {
            $fresh = InstallmentPlan::query()->lockForUpdate()->findOrFail($plan->getKey());
            $fresh->transitionTo(PlanStatus::PAUSED, $this->context('paused', $reason));

            return $fresh;
        });
    }

    /**
     * paused → active. If the next charge date elapsed while paused, snap it to today
     * so the scheduler resumes promptly with ONE charge — never a backlog of every
     * cycle that was missed during the pause.
     */
    public function resume(InstallmentPlan $plan, ?string $reason = null): InstallmentPlan
    {
        return DB::transaction(function () use ($plan, $reason): InstallmentPlan {
            $fresh = InstallmentPlan::query()->lockForUpdate()->findOrFail($plan->getKey());

            // A plan WE paused for an unpaid cycle keeps the date it owes. Snapping
            // it to today would throw away the one thing the hold exists to keep —
            // the billing day — and turn "resume" into "forgive last month". The
            // scheduler picks the plan up on that past date and asks once more;
            // the stamp stays until the money actually lands.
            $heldByUs = $fresh->payment_failed_at !== null;

            /*
             * A resumed plan must end up with a clock. Two ways it can lack one:
             * a date that elapsed while it was paused, and NO DATE AT ALL — the
             * shape a migrated member arrives in when their file said past_due,
             * and the shape any plan left at `failed` carries. Without the second
             * case "Resume" produced an ACTIVE subscription the scheduler would
             * never look at: a button that reports success and changes nothing,
             * which is worse than one that refuses.
             *
             * Today, in both cases, so the scheduler picks it up promptly with ONE
             * charge — never a backlog of the cycles that went by.
             */
            $needsClock = $fresh->next_charge_at === null || $fresh->next_charge_at->isPast();

            // …unless the shop gives this subscription away. A comped member has
            // no clock BY DESIGN, and "resume" for them means "they are a member
            // again", never "start collecting today". The engine would refuse the
            // charge anyway; minting the date would still put them on the
            // merchant's upcoming-charges screen as money that is coming in.
            if ($fresh->no_charge) {
                $needsClock = false;
            }

            if (! $heldByUs && $needsClock) {
                $fresh->forceFill(['next_charge_at' => now()->startOfDay()])->save();
            }

            $fresh->transitionTo(PlanStatus::ACTIVE, $this->context('resumed', $reason));

            return $fresh;
        });
    }

    /**
     * active|paused|awaiting_first_payment|failed → cancelled. Stops the clock
     * (next_charge_at = null, defence in depth on top of the status filter) and emails
     * the customer the cancellation notice. Does NOT refund — a refund is a separate,
     * explicit money-out action.
     *
     * $notify exists for cancellations the customer must not hear about, because
     * from where they stand nothing was cancelled. Two of them, both from the
     * account-offer path: the plan created for a switch that failed at the gateway
     * (it lived for one attempt and never billed anybody), and the OLD plan a
     * successful switch replaced (telling somebody "your subscription is
     * cancelled" a second after they upgraded reads as the upgrade going wrong).
     * The Timeline still records every one — silence is toward the shopper, never
     * toward the audit.
     */
    public function cancel(InstallmentPlan $plan, ?string $reason = null, bool $notify = true): InstallmentPlan
    {
        $cancelled = DB::transaction(function () use ($plan, $reason): InstallmentPlan {
            $fresh = InstallmentPlan::query()->lockForUpdate()->findOrFail($plan->getKey());
            $fresh->transitionTo(PlanStatus::CANCELLED, $this->context('cancelled', $reason));

            if ($fresh->next_charge_at !== null) {
                $fresh->forceFill(['next_charge_at' => null])->save();
            }

            return $fresh;
        });

        if ($notify) {
            $this->sendCancellationEmail($cancelled, $reason);
            // The owner hears about the same cancellations the customer does — never the
            // silent ones (a plan replaced by a switch, a refund the owner made).
            if ($cancelled->shop instanceof Shop) {
                app(OwnerAlertSender::class)->send($cancelled->shop, $cancelled, MerchantMailSettings::OWNER_ALERT_CANCELLED, null, 'plan', ['reason' => $reason]);
            }
        }

        return $cancelled;
    }

    /** Best-effort customer email — a mail failure never undoes the cancellation. */
    private function sendCancellationEmail(InstallmentPlan $plan, ?string $reason): void
    {
        $to = (string) ($plan->customer_email ?? '');
        if ($to === '') {
            return;
        }

        // The merchant's own switch (Settings → Email → which emails go out).
        // The cancellation still happens and is still on the Timeline; only the
        // notice is withheld.
        if (! app(MailPolicy::class)->allowsAndLogs(
            $plan->shop,
            MerchantMailSettings::TEMPLATE_PLAN_CANCELLED,
            ['plan_id' => $plan->getKey()],
        )) {
            return;
        }

        try {
            // Per-shop mailer built at RUN time — cancel() is called from queued
            // jobs and admin requests alike, and on a Horizon worker the old
            // configurator + facade pattern cached the first shop's relay for
            // every later shop's mail on the same process.
            CampaignMailer::for($plan->shop)->to($to)->send(new PlanCancelledMail(
                shop: $plan->shop,
                plan: $plan,
                cancellationReason: $reason,
            ));
        } catch (\Throwable $e) {
            Log::warning('lifecycle.cancellation_email_failed', [
                'plan_id' => $plan->getKey(),
                'shop_id' => $plan->shop_id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** @return array<string, mixed> the Timeline detail bag for the transition. */
    private function context(string $action, ?string $reason): array
    {
        $context = ['action' => $action];
        if ($reason !== null && trim($reason) !== '') {
            $context['reason'] = trim($reason);
        }

        return $context;
    }
}
