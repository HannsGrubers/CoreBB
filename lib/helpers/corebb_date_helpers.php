<?php
/*-------------------------------------------------------
 | corebb_date_helpers.php - VN/CoreBB date conversion.
 |
 | Owns the legacy VN-style timestamp formatting helpers
 | that are still used across topic, post, PM, profile,
 | import, and admin display paths.
 +-------------------------------------------------------*/

/** Preserve the precision of legacy month/year account dates such as "May 26". */
function corebb_account_month_label(string $value): ?string
{
    if (!preg_match('/^[A-Za-z]{3} \d{2}$/D', $value)) { return null; }
    $month = DateTimeImmutable::createFromFormat('!M y', $value);
    return $month === false ? null : $month->format('M Y');
}

/**
 * Usage: Convert a Unix timestamp to the stored VN/CoreBB datetime string.
 * Referenced by: import and legacy timestamp conversion code.
 *
 * @param mixed $timestamp Unix timestamp accepted by date().
 * @return string Datetime string in YYYY-M-D HH:MM:SS form.
 */
function convert_to_timestamp_raw($timestamp)
{
    // Set to the hour difference from PST when importing timestamps from another server timezone.
    $timeZone = "0";

    $datearr[5] = date("s", $timestamp - ($timeZone * 3600));
    $datearr[4] = date("i", $timestamp - ($timeZone * 3600));
    $datearr[3] = date("H", $timestamp - ($timeZone * 3600));
    $datearr[2] = date("y", $timestamp - ($timeZone * 3600));
    $datearr[1] = date("d", $timestamp - ($timeZone * 3600));
    $datearr[0] = date("n", $timestamp - ($timeZone * 3600));

    return "20" . $datearr[2] . "-" . $datearr[0] . "-" . $datearr[1] . " " . $datearr[3] . ":" . $datearr[4] . ":" . $datearr[5];
}

/**
 * Parse a VN display date. Time alone means today; month/day alone uses this year.
 * Two-digit archive years are in the 2000s. Return an empty string for unknown dates.
 */
function convert_to_timestamp($vndate)
{
    $pattern = '~^(?:(?<month>[0-9]{1,2})/(?<day>[0-9]{1,2})(?:/(?<year>[0-9]{2}|[0-9]{4}))?\s+)?'
        . '(?<hour>[0-9]{1,2}):(?<minute>[0-5][0-9])\s*(?<period>am|pm)?$~iD';
    if (!is_string($vndate) || !preg_match($pattern, trim($vndate), $parts, PREG_UNMATCHED_AS_NULL)) {
        return '';
    }

    $today = new DateTimeImmutable('today');
    $year = $parts['year'] ?? $today->format('Y');
    $year = strlen($year) === 2 ? 2000 + (int)$year : (int)$year;
    $month = (int)($parts['month'] ?? $today->format('n'));
    $day = (int)($parts['day'] ?? $today->format('j'));
    if (!checkdate($month, $day, $year)) {
        return '';
    }

    $hour = (int)$parts['hour'];
    if ($parts['period'] !== null) {
        if ($hour < 1 || $hour > 12) {
            return '';
        }
        $hour = $hour % 12 + (strtolower($parts['period']) === 'pm' ? 12 : 0);
    } elseif ($hour > 23) {
        return '';
    }
    return sprintf('%04d-%02d-%02d %02d:%s:00', $year, $month, $day, $hour, $parts['minute']);
}

/**
 * Usage: Convert a database datetime into the short VN-style display date.
 * Referenced by: legacy topic, post, PM, and profile display code.
 *
 * @param mixed $timestamp Datetime string accepted by strtotime().
 * @return string Short date/time label for the current year/day context.
 */
function convert_to_vndate($timestamp)
{
    $timestamp = strtotime($timestamp);
    $timeZone = "0";

    if (date("y", time() - ($timeZone * 3600)) != date("y", $timestamp)) {
        return date("n/j/y g:ia", $timestamp);
    }
    if (
        date("y", time() - ($timeZone * 3600)) == date("y", $timestamp)
        && date("n", time() - ($timeZone * 3600)) == date("n", $timestamp)
        && date("d", time() - ($timeZone * 3600)) == date("d", $timestamp)
    ) {
        return date("g:ia", $timestamp);
    }
    return date("n/j g:ia", $timestamp);
}
