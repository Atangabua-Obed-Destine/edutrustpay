<?php

declare(strict_types=1);

namespace EdutrustPay\Contract;

/**
 * The contract version.
 *
 * Four independently-deployed codebases implement this contract: the EdutrustPay
 * console (Laravel 12), paxhitestbed (Laravel 10), edutrustshsm (Laravel 12) and
 * posinnova (Laravel 9). They upgrade on different days. Every payload therefore
 * carries the version it was built against, the ingest API returns the version it
 * currently speaks, and each institution records the version it is expected to
 * send — so a rollout can be staged rather than flag-day.
 */
final class ContractVersion
{
    /** The version this package implements. */
    public const CURRENT = '1.12';

    /** Versions this package can still read. */
    public const SUPPORTED = ['1.0', '1.1', '1.2', '1.3', '1.4', '1.5', '1.6', '1.7', '1.8', '1.9', '1.10', '1.11', '1.12'];

    /** The version that added financial.group_names. */
    public const GROUP_NAMES_FROM = '1.2';

    /** Students per class, and the staff part, arrived together. */
    public const STUDENTS_AND_STAFF_FROM = '1.3';

    /** The fee position for the academic year. */
    public const FEES_FROM = '1.4';

    /** The four health facility parts: activity, pharmacy, insurance, controls. */
    public const HEALTH_FROM = '1.5';

    /** Indicators a body defines, and the signed catalogue request. */
    public const INDICATORS_FROM = '1.6';

    /** Indicators broken down their own way, options, quarterly lines, registered rule kinds. */
    public const BREAKDOWNS_FROM = '1.7';

    /** More rule parameters: who counts (sex, age, pregnancy), lab values and species, visit and dose details. No payload change. */
    public const RULE_PARAMS_FROM = '1.8';

    /**
     * Lines that add up other rules (kind "sum"), diagnoses with or without a
     * test (test_tag and tested), and a closed month filed again when the
     * indicator values confirmed for it change. No payload change.
     */
    public const SUMS_FROM = '1.9';

    /**
     * The month day by day (capability "daily"): each day that has ended, with
     * its money in and out, its patients and notifiable diseases, and the
     * essential drugs out at its close. Still inside the monthly report.
     */
    public const DAILY_FROM = '1.10';

    /**
     * A business body's shops (contract 1.11): their own documents beside the
     * monthly report: trade (how the days went), stock (what each shop holds),
     * move (goods asked of or sent to another shop of the same owner), and two
     * signed questions, sister-stock and moves. The monthly report is unchanged.
     */
    public const TRADE_FROM = '1.11';

    /**
     * A warehouse beside an owner's shops, kept in the console itself: it buys,
     * and sends goods to the shops; it never sells. Goods go to a named location
     * of a shop, each shop keeps its own product codes (the console knows which
     * code is which product), and the owner can order goods from one place to
     * another. New fields of stock, move and sister-stock, all optional.
     */
    public const WAREHOUSE_FROM = '1.12';

    public static function supports(string $version): bool
    {
        return in_array($version, self::SUPPORTED, true);
    }
}
