<?php

use Illuminate\Database\Capsule\Manager as Capsule;

/**
 * Serialises payment crediting per Razorpay payment id.
 *
 * The callback and the webhook can both arrive for the same payment, and the
 * callback can be replayed in parallel. Without a lock, every concurrent request
 * passes the "already recorded?" check before any of them writes, and the
 * payment is credited more than once.
 *
 * MySQL named locks are held per connection, so each PHP request gets its own
 * and they work across web servers sharing the WHMCS database.
 */
class RZPPaymentLock
{
    const LOCK_TIMEOUT_SECONDS = 10;

    /**
     * Acquire the lock for a payment id. Released automatically when the
     * request ends, including on exit/die (WHMCS's checkCb* helpers die).
     *
     * @param  string $paymentId
     * @return bool   true if the lock is held; false on timeout or database error
     */
    public static function acquire($paymentId)
    {
        $lockName = self::lockName($paymentId);

        try
        {
            $row = Capsule::selectOne('SELECT GET_LOCK(?, ?) AS acquired', [$lockName, self::LOCK_TIMEOUT_SECONDS]);
        }
        catch (Exception $e)
        {
            // Callers treat false as "not acquired": nothing is credited and the
            // failure is logged, instead of an uncaught exception (HTTP 500).
            return false;
        }

        if ((isset($row->acquired) === false) or ((int) $row->acquired !== 1))
        {
            return false;
        }

        register_shutdown_function(function () use ($lockName) {
            try
            {
                Capsule::selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName]);
            }
            catch (Exception $e)
            {
                // The lock is released anyway when the connection closes.
            }
        });

        return true;
    }

    /**
     * Whether a payment with this transaction id is already recorded in WHMCS.
     * Same check as WHMCS's checkCbTransID(), without dying.
     *
     * @param  string $paymentId
     * @return bool
     */
    public static function isRecorded($paymentId)
    {
        return Capsule::table('tblaccounts')->where('transid', '=', $paymentId)->exists();
    }

    private static function lockName($paymentId)
    {
        // MySQL lock names are limited to 64 characters.
        return substr('rzp_whmcs_' . $paymentId, 0, 64);
    }
}
