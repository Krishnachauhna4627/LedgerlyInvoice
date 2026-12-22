<?php

namespace App\Validation;

use App\Libraries\Gst;

/**
 * Custom rules for the Ledgerly rule groups in Config\Validation.
 * Values are already cleaned (trimmed, coerced, '' → null) by BaseController::validated().
 */
class LedgerlyRules
{
    /**
     * A number with at most $params decimals (2 for rupees and GST %, 3 for quantities): what its DECIMAL column
     * keeps. More would be rounded away silently when saved (a rate of 0.005 stored as 0.01, 0.001 as 0).
     */
    public function max_decimals($value, string $params): bool
    {
        if (! is_int($value) && ! is_float($value)) {
            return true; // js_number reports it
        }

        return round((float) $value, (int) $params) === (float) $value;
    }

    /**
     * A data URL of a real PNG, JPEG or WebP image: valid base64 whose bytes start with that format's signature
     * (not just any text after "data:image/png;base64,").
     */
    public function image_data_url($value): bool
    {
        if (! is_string($value) || preg_match('/^data:image\/(png|jpeg|webp);base64,([A-Za-z0-9+\/]+={0,2})\z/', $value, $m) !== 1) {
            return false;
        }
        $bytes = base64_decode($m[2], true);
        if ($bytes === false || strlen($bytes) < 12) {
            return false;
        }

        return match ($m[1]) {
            'png'  => str_starts_with($bytes, "\x89PNG\r\n\x1a\n"),
            'jpeg' => str_starts_with($bytes, "\xFF\xD8\xFF"),
            'webp' => str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP',
        };
    }

    /**
     * One line of plain text: no line breaks or other control characters. Names are put into emails
     * ("Hi {name},"), where a line break would let anyone add their own lines to a message we send.
     */
    public function single_line($value): bool
    {
        return is_string($value) && preg_match('/[\p{Cc}\x{2028}\x{2029}' . self::BIDI_CONTROLS . ']/u', $value) !== 1;
    }

    // Characters that reorder text on screen (a name can display reversed or hide what follows).
    private const BIDI_CONTROLS = '\x{202A}-\x{202E}\x{2066}-\x{2069}';

    /**
     * Something you can see: not only spaces, no-break / ideographic spaces or zero-width characters
     * (PHP's trim() leaves those, so "\u{200B}" would count as filled in).
     */
    public function visible($value): bool
    {
        return is_string($value) && preg_match('/[^\s\p{Z}\p{Cf}]/u', $value) === 1;
    }

    /**
     * An account email: plain ASCII and valid. Look-alike addresses with accents or invisible characters
     * (owner@exámple.com) are refused: the database's accent-insensitive comparison would match them to
     * someone else's account.
     */
    public function account_email($value): bool
    {
        return is_string($value) && preg_match('/^[\x21-\x7E]+$/', $value) === 1
            && filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * At most $params bytes (UTF-8), for a limit counted in bytes: bcrypt only uses a password's first 72 bytes, so a
     * longer one would let a different password that starts the same way log in.
     */
    public function max_bytes($value, string $params): bool
    {
        return ! is_string($value) || strlen($value) <= (int) $params;
    }

    /**
     * New passwords: no control characters (a NUL byte makes bcrypt throw, which was a 500).
     */
    public function password_chars($value): bool
    {
        return is_string($value) && preg_match('/[\x00-\x1F\x7F]/', $value) !== 1;
    }

    /**
     * New passwords: at least one letter (A–Z or a–z). Keep in step with frontend core/auth/password-rules.ts.
     */
    public function password_letter($value): bool
    {
        return is_string($value) && preg_match('/[A-Za-z]/', $value) === 1;
    }

    /**
     * New passwords: at least one number (0–9).
     */
    public function password_number($value): bool
    {
        return is_string($value) && preg_match('/[0-9]/', $value) === 1;
    }

    /**
     * New passwords: at least one special character (anything but a letter, number or space, e.g. @ # $ !).
     */
    public function password_special($value): bool
    {
        return is_string($value) && preg_match('/[^A-Za-z0-9\s]/', $value) === 1;
    }

    /**
     * A GST state code; state_code[nullable] also allows null (but not '').
     */
    public function state_code($value, ?string $params = null): bool
    {
        return ($value === null && $params === 'nullable') || in_array($value, Gst::STATE_CODES, true);
    }

    /**
     * Empty (null) or a valid 15-character GSTIN.
     */
    public function gstin($value, ?string &$error = null): bool
    {
        if ($value === null) {
            return true;
        }
        if (! is_string($value) || preg_match(Gst::GSTIN_PATTERN, $value) !== 1) {
            return false; // the field's own message
        }
        if (! Gst::gstinChecksumValid($value)) {
            $error = "This GSTIN's last character doesn't match. Please check it.";

            return false;
        }

        return true;
    }

    /**
     * Empty (null) or one of the fixed units of measure.
     */
    public function unit($value): bool
    {
        return $value === null || in_array($value, Gst::UNITS, true);
    }

    /**
     * Indian mobile: 10 digits starting with 6–9 (+91 / 0 prefix already removed). Empty (null) is allowed.
     */
    public function indian_mobile($value): bool
    {
        return $value === null || (is_string($value) && preg_match('/^[6-9]\d{9}$/', $value) === 1);
    }

    /**
     * Empty (null) or a valid email address.
     */
    public function optional_email($value): bool
    {
        return $value === null || (is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL) !== false);
    }

    /**
     * A real calendar day as 'YYYY-MM-DD' (see is_iso_date()) from 1900 to 2099; iso_date[nullable] also allows null (but not '').
     */
    public function iso_date($value, ?string $params = null): bool
    {
        if ($value === null && $params === 'nullable') {
            return true;
        }

        // A real calendar day: MySQL (non-strict) would store 2026-02-30 as 0000-00-00. Dates on documents are
        // 1900–2099: year 0001 or 9999 is always a typo (?from / ?to filters still take any real day).
        return is_iso_date($value) && $value >= '1900-01-01' && $value <= '2099-12-31';
    }

    /**
     * A finite number (after the 'number' cleaner, which coerces like JavaScript's Number()).
     */
    public function js_number($value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite($value);
    }

    /**
     * A whole number within JavaScript's safe range (Number.isSafeInteger, like zod's .int()). Used for ids: a larger
     * value such as 1e20 can't become a PHP int (a 500), and no id is ever that big.
     */
    public function js_integer($value): bool
    {
        return $this->js_number($value) && floor($value) == $value && abs($value) <= 9007199254740991;
    }

    /**
     * Error message names the type received, like zod: "Invalid input: expected boolean, received string".
     */
    public function boolean($value, ?string &$error = null): bool
    {
        if (is_bool($value)) {
            return true;
        }
        $error = 'Invalid input: expected boolean, received ' . self::jsType($value);

        return false;
    }

    /**
     * A string (use after permit_empty for optional text). Error message like zod's.
     */
    public function text($value, ?string &$error = null): bool
    {
        if (! is_string($value)) {
            $error = 'Invalid input: expected string, received ' . self::jsType($value);

            return false;
        }
        // Line breaks and tabs are fine (addresses, terms); other control and text-direction characters are not.
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F' . self::BIDI_CONTROLS . ']/u', $value) === 1) {
            $error = 'Remove hidden control characters.';

            return false;
        }

        return true;
    }

    /**
     * The JavaScript type name of a decoded JSON value, for zod-style messages.
     *
     * @param mixed $value
     */
    public static function jsType($value): string
    {
        return match (true) {
            is_string($value)                => 'string',
            is_int($value), is_float($value) => 'number',
            is_bool($value)                  => 'boolean',
            $value === null                  => 'null',
            default                          => array_is_list($value) ? 'array' : 'object',
        };
    }

    /**
     * A JSON array with between min and max entries, e.g. list_size[1,200].
     */
    public function list_size($value, string $params): bool
    {
        [$min, $max] = array_map('intval', explode(',', $params));

        return is_array($value) && array_is_list($value) && count($value) >= $min && count($value) <= $max;
    }
}
