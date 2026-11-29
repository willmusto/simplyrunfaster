<?php
/**
 * StripeWebhook — verifies and processes Stripe webhook events.
 *
 * Reached via POST /webhook/stripe (wired in index.php BEFORE the /app router
 * so it is publicly accessible with no session). Every event is signature-
 * verified with STRIPE_WEBHOOK_SECRET and logged to stripe_webhook_log;
 * only committed event_ids are acknowledged without reprocessing.
 *
 * Register the endpoint in the Stripe dashboard:
 *   https://simplyrunfaster.com/webhook/stripe
 */
class StripeWebhook
{
    public static function handle(): void
    {
        $payload   = file_get_contents('php://input') ?: '';
        $sigHeader = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';
        $secret    = defined('STRIPE_WEBHOOK_SECRET') ? STRIPE_WEBHOOK_SECRET : '';

        if (!class_exists('Stripe\\Webhook') || $secret === '') {
            http_response_code(500);
            error_log('StripeWebhook: SDK missing or STRIPE_WEBHOOK_SECRET unset; event rejected.');
            echo 'webhook not configured';
            return;
        }

        try {
            $event = \Stripe\Webhook::constructEvent($payload, $sigHeader, $secret);
        } catch (\Throwable $e) {
            http_response_code(400);
            error_log('StripeWebhook: signature verification failed: ' . $e->getMessage());
            echo 'invalid signature';
            return;
        }

        try {
            $db = Database::get();
            $eventId = (string)($event['id'] ?? '');
            $type = (string)($event['type'] ?? '');
            if (!preg_match('/^evt_[A-Za-z0-9_]{1,240}$/D', $eventId) || $type === '' || strlen($type) > 128) {
                http_response_code(400); echo 'invalid event'; return;
            }
            $result = self::process($db, $eventId, $type, $payload, function () use ($event, $type, $db) {
                return self::dispatch($type, $event['data']['object'] ?? [], $db);
            });
            http_response_code(200); echo $result;
        } catch (\Throwable $e) {
            // Retain the unprocessed row and allow signed Stripe redelivery.
            // Never log the body, provider credentials or customer details.
            error_log('StripeWebhook: processing failed; retry required');
            http_response_code(503); echo 'retry';
        }
    }

    /** Exactly one committed DB effect per event ID, including redelivery. */
    public static function process(PDO $db, string $eventId, string $type, string $payload, callable $dispatch): string
    {
        if ($db->inTransaction()) throw new RuntimeException('Independent transaction required');
        // Refuse to claim transactional protection for a historical MyISAM
        // deployment. Schema conversion is a reviewed staging operation only.
        $engines = $db->query("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('users','stripe_webhook_log')")->fetchAll(PDO::FETCH_KEY_PAIR);
        if (count($engines)!==2 || ($engines['users']??'')!=='InnoDB' || ($engines['stripe_webhook_log']??'')!=='InnoDB') {
            throw new RuntimeException('Transactional billing schema required');
        }
        $unique = $db->query("SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='stripe_webhook_log' GROUP BY INDEX_NAME HAVING MAX(NON_UNIQUE)=0 AND COUNT(*)=1 AND MAX(COLUMN_NAME)='event_id'")->fetchColumn();
        if (!$unique) throw new RuntimeException('Unique event identity required');
        // Commit the receipt separately; an exception during dispatch must not
        // erase the evidence or convert an unprocessed event into a duplicate.
        $stmt=$db->prepare('INSERT INTO stripe_webhook_log (event_id,event_type,payload,received_at,processed) VALUES (?,?,?,NOW(),0) ON DUPLICATE KEY UPDATE event_id=event_id');
        $stmt->execute([$eventId,$type,$payload]);
        $db->beginTransaction();
        try {
            $stmt=$db->prepare('SELECT event_type,payload,processed FROM stripe_webhook_log WHERE event_id=? FOR UPDATE');
            $stmt->execute([$eventId]);$row=$stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row || $row['event_type']!==$type || !hash_equals(hash('sha256',$row['payload']),hash('sha256',$payload))) throw new RuntimeException('Event identity mismatch');
            if ((int)$row['processed']===1) {$db->commit();return 'duplicate';}
            $notify=$dispatch();
            $stmt=$db->prepare('UPDATE stripe_webhook_log SET processed=1 WHERE event_id=? AND processed=0');
            $stmt->execute([$eventId]);
            if ($stmt->rowCount()!==1) throw new RuntimeException('Receipt acknowledgement mismatch');
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
        // Notifications are best-effort after commit, not part of the billing
        // transaction. Redelivery never repeats them; uncertain delivery is
        // inspected manually rather than sending duplicates.
        if (is_callable($notify)) {
            try {$notify();} catch (\Throwable $e) {error_log('StripeWebhook: post-commit notification needs inspection');}
        }
        return 'ok';
    }

    private static function dispatch(string $type, $object, PDO $db): ?callable
    {
        if (!in_array($type, ['customer.subscription.created','customer.subscription.updated','customer.subscription.deleted','invoice.payment_failed','invoice.payment_succeeded'], true)) return null;
        $customer=(string)($object['customer']??'');
        if ($customer==='') throw new RuntimeException('Event missing customer');
        // Serialize all events for the same local account, including distinct
        // event IDs, and reject ambiguous customer-to-account mappings.
        $stmt=$db->prepare('SELECT id FROM users WHERE stripe_customer_id=? FOR UPDATE');
        $stmt->execute([$customer]);$ids=$stmt->fetchAll(PDO::FETCH_COLUMN);
        if (count($ids)!==1) throw new RuntimeException('Customer mapping not unique');
        $userId=(int)$ids[0];
        $client=Billing::client();
        if (!$client) throw new RuntimeException('Stripe unavailable');
        // Read current provider truth instead of blindly applying an old
        // subscription/invoice snapshot; never grant access on a failed lookup.
        $subs=$client->subscriptions->all(['customer'=>$customer,'status'=>'all','limit'=>100]);
        if (!empty($subs->has_more)) throw new RuntimeException('Subscription inventory incomplete');
        $current=[];$canceled=[];
        foreach ($subs->data as $sub) {
            if ((string)($sub['customer']??'')!==$customer) throw new RuntimeException('Customer mismatch');
            if (in_array((string)($sub['status']??''),['canceled','incomplete_expired'],true)) $canceled[]=$sub;
            else $current[]=$sub;
        }
        if (count($current)>1) throw new RuntimeException('Multiple subscriptions require reconciliation');
        if (!$current) {
            // Only revoke if the current provider state confirms cancellation,
            // not merely because an old event says so.
            if (!$canceled) throw new RuntimeException('No reconciled subscription');
            usort($canceled,static fn($a,$b)=>(int)($b['created']??0)<=>(int)($a['created']??0));
            $sub=$canceled[0];
        } else $sub=$current[0];
        $prior=Billing::userBillingRow($userId,$db);
        Billing::syncSubscription($sub,$userId,$db);
        $updated=Billing::userBillingRow($userId,$db);
        if (($updated['subscription_status']??'')!=='past_due') return null;
        if (!empty($prior['grace_period_ends'])) return null;
        $grace=gmdate('Y-m-d',strtotime('+'.(defined('BILLING_GRACE_DAYS')?BILLING_GRACE_DAYS:7).' days'));
        $db->prepare('UPDATE users SET grace_period_ends=? WHERE id=?')->execute([$grace,$userId]);
        $name=self::userName($userId,$db);$coach=self::coachUserIdForAthleteUser($userId,$db);
        $athlete=self::athleteIdForUser($userId,$db);
        return static function() use($userId,$name,$coach,$athlete) {
            Notifications::send($userId,'payment_failed_athlete',[]);
            if ($coach) Notifications::send($coach,'payment_failed_coach',['athlete_name'=>$name,'athlete_id'=>$athlete]);
        };
    }

    // ── lookups ──────────────────────────────────────────────────────────────

    private static function userIdForCustomer(string $customerId, PDO $db): ?int
    {
        if ($customerId === '') return null;
        $stmt = $db->prepare('SELECT id FROM users WHERE stripe_customer_id = ? LIMIT 1');
        $stmt->execute([$customerId]);
        $id = $stmt->fetchColumn();
        return $id ? (int)$id : null;
    }

    private static function userName(int $userId, PDO $db): string
    {
        $stmt = $db->prepare('SELECT name FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$userId]);
        return (string)($stmt->fetchColumn() ?: 'Your athlete');
    }

    private static function athleteIdForUser(int $userId, PDO $db): int
    {
        $stmt = $db->prepare('SELECT id FROM athletes WHERE user_id = ? LIMIT 1');
        $stmt->execute([$userId]);
        return (int)($stmt->fetchColumn() ?: 0);
    }

    private static function coachUserIdForAthleteUser(int $userId, PDO $db): ?int
    {
        $stmt = $db->prepare('SELECT coach_id FROM athletes WHERE user_id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $cid = $stmt->fetchColumn();
        return $cid ? (int)$cid : null;
    }
}
