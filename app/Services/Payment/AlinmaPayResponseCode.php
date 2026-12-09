<?php

namespace App\Services\Payment;

/**
 * What an AlinmaPay responseCode means for OUR payment (API spec, Section 14 "Response Code").
 *
 *  - PAID: only "000" (Transaction Successful).
 *  - PENDING: "001" is "Transaction Initiated" — it is what AlinmaPay returns when a payment is CREATED
 *    (Section 4.1's "Sample response for payment ID generation", before the customer has paid), so it must
 *    never be read as paid. "509" is "Request in progress".
 *  - DECLINED: a real answer about the customer's payment — the card-issuer declines (5xx, e.g. 505 Do not
 *    honour, 551 Insufficient funds, 554 Expired card), cancelled by the customer (624), 3-D Secure failed
 *    (625), risk/negative-list/card checks.
 *  - INCONCLUSIVE: everything else. Those codes describe OUR request or the gateway's setup, not the
 *    customer's payment — e.g. 660 "Invalid tran message id" (we asked about the wrong transaction), 659,
 *    916 "Terminal is not supported for Link Based API Payment", 6xx validation errors, 2xx terminal/merchant
 *    configuration. A payment must never be marked failed on one of those: the customer may well have paid.
 */
final class AlinmaPayResponseCode
{
    public const PAID = 'paid';
    public const PENDING = 'pending';
    public const DECLINED = 'declined';
    public const INCONCLUSIVE = 'inconclusive';

    private const PENDING_CODES = ['001', '509'];

    /** 5xx codes that are approvals / still-in-progress, not declines. */
    private const NON_DECLINE_5XX = ['508', '509', '510', '511', '516', '576', '579', '580', '581'];

    /** Declines outside the 5xx issuer range. */
    private const OTHER_DECLINES = ['205', '206', '218', '220', '221', '222', '223', '226', '259', '364', '624', '625'];

    public static function classify(?string $code): string
    {
        $code = trim((string) $code);

        if ($code === '000') {
            return self::PAID;
        }

        if (in_array($code, self::PENDING_CODES, true)) {
            return self::PENDING;
        }

        if (in_array($code, self::OTHER_DECLINES, true)) {
            return self::DECLINED;
        }

        if (preg_match('/^5\d\d$/', $code) && ! in_array($code, self::NON_DECLINE_5XX, true)) {
            return self::DECLINED;
        }

        return self::INCONCLUSIVE;
    }
}
