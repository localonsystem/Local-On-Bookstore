<?php
// Every input rule in one place. v_*() returns an error string, or null when the value is valid.
// localon.js mirrors these rules for convenience only; this file is authoritative.

const LIM_USERNAME_MIN = 3;
const LIM_USERNAME_MAX = 20;
const LIM_PASSWORD_MIN = 8;
const LIM_PASSWORD_MAX = 64;
const LIM_EMAIL_MAX    = 100;
const LIM_NAME_MAX     = 40;
const LIM_WORD_MAX     = 30;
const LIM_AUTHOR_MAX   = 60;
const LIM_TITLE_MAX    = 120;
const LIM_SYNOPSIS_MAX = 1000;
const LIM_MESSAGE_MAX  = 500;
const LIM_SEARCH_MAX   = 60;
const MIN_AGE_YEARS    = 18;
const MAX_AGE_YEARS    = 120;
// Price ceiling of ₱20,000: above any realistic shelf or collector edition sold at the counter.
const PRICE_MIN = 1.00;
const PRICE_MAX = 20000.00;
const STOCK_MAX = 500;

function v_clean($s) {
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string)$s);
    $s = preg_replace('/[ \t]+/u', ' ', $s);
    return trim($s);
}
function v_clean_multiline($s) {
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string)$s);
    $s = str_replace("\r\n", "\n", $s);
    $s = preg_replace("/[ \t]+/u", ' ', $s);
    $s = preg_replace("/\n{3,}/", "\n\n", $s);
    return trim($s);
}
function v_title_case($s) { return mb_convert_case($s, MB_CASE_TITLE, 'UTF-8'); }

function v_username($s) {
    if (!preg_match('/^[A-Za-z0-9_]+$/', $s)) return "Username can only contain letters, numbers and underscores.";
    $n = strlen($s);
    if ($n < LIM_USERNAME_MIN || $n > LIM_USERNAME_MAX) return "Username must be " . LIM_USERNAME_MIN . "–" . LIM_USERNAME_MAX . " characters.";
    return null;
}
function v_password($s) {
    $n = strlen($s);
    if ($n < LIM_PASSWORD_MIN) return "Password must be at least " . LIM_PASSWORD_MIN . " characters.";
    if ($n > LIM_PASSWORD_MAX) return "Password can be at most " . LIM_PASSWORD_MAX . " characters.";
    if (preg_match('/[\x00-\x1F\x7F]/', $s)) return "Password contains invalid characters.";
    return null;
}
function v_email($s, $required = false) {
    if ($s === '') return $required ? "Email is required." : null;
    if (mb_strlen($s) > LIM_EMAIL_MAX) return "Email is too long (max " . LIM_EMAIL_MAX . " characters).";
    if (!filter_var($s, FILTER_VALIDATE_EMAIL)) return "Please enter a valid email address.";
    return null;
}
function v_person_name($s, $label, $required = false) {
    if ($s === '') return $required ? "$label is required." : null;
    if (mb_strlen($s) > LIM_NAME_MAX) return "$label is too long (max " . LIM_NAME_MAX . " characters).";
    if (!preg_match('/^\p{L}[\p{L} .\'\-]*$/u', $s)) return "$label can only contain letters, spaces, hyphens, apostrophes and periods.";
    return null;
}
function v_word($s, $label) {
    if ($s === '') return "$label is required.";
    if (mb_strlen($s) > LIM_WORD_MAX) return "$label is too long (max " . LIM_WORD_MAX . " characters).";
    if (!preg_match('/^\p{L}[\p{L} \'\-]*$/u', $s)) return "$label can only contain words — letters, spaces, hyphens and apostrophes (no numbers or symbols).";
    return null;
}
function v_author($s) {
    if ($s === '') return "Author is required.";
    if (mb_strlen($s) > LIM_AUTHOR_MAX) return "Author is too long (max " . LIM_AUTHOR_MAX . " characters).";
    if (!preg_match('/^\p{L}[\p{L} .\'\-]*$/u', $s)) return "Author can only contain words — letters, spaces, periods, hyphens and apostrophes (no numbers or symbols).";
    return null;
}
function v_book_title($s) {
    if ($s === '') return "Title is required.";
    if (mb_strlen($s) > LIM_TITLE_MAX) return "Title is too long (max " . LIM_TITLE_MAX . " characters).";
    if (!preg_match('/^[\p{L}\p{N}][\p{L}\p{N} .,:;\'"!?&()\-]*$/u', $s)) return "Title may only use letters, numbers, spaces and basic punctuation (. , : ; ' \" ! ? & ( ) -).";
    return null;
}
function v_text($s, $max, $label, $required = false) {
    if ($s === '') return $required ? "$label is required." : null;
    if (mb_strlen($s) > $max) return "$label is too long (max $max characters).";
    return null;
}
function v_price($p) {
    if (!is_numeric($p)) return "Price must be a number.";
    if ($p < PRICE_MIN || $p > PRICE_MAX) return "Price must be between ₱" . number_format(PRICE_MIN, 2) . " and ₱" . number_format(PRICE_MAX, 2) . ".";
    return null;
}
function v_stock($n) {
    if (!is_numeric($n) || (int)$n != $n) return "Stock must be a whole number.";
    if ($n < 0 || $n > STOCK_MAX) return "Stock must be between 0 and " . STOCK_MAX . ".";
    return null;
}
function v_birthday($s, $required = true) {
    if ($s === '' || $s === '0000-00-00') return $required ? "Birthday is required." : null;
    $d = DateTime::createFromFormat('Y-m-d', $s);
    if (!$d || $d->format('Y-m-d') !== $s) return "Please enter a valid birthday.";
    $now = new DateTime('today');
    if ($d > $now) return "Birthday cannot be in the future.";
    $age = $d->diff($now)->y;
    if ($age < MIN_AGE_YEARS) return "You must be at least " . MIN_AGE_YEARS . " years old.";
    if ($age > MAX_AGE_YEARS) return "Please enter a valid birthday.";
    return null;
}
function v_gender($g) {
    return in_array($g, ['Male', 'Female', 'Other', ''], true) ? null : "Please choose a valid gender option.";
}
function v_filter_date($s) {
    if ($s === '' || $s === null) return '';
    $d = DateTime::createFromFormat('Y-m-d', $s);
    if (!$d || $d->format('Y-m-d') !== $s) return '';
    return ($d > new DateTime('today')) ? date('Y-m-d') : $s;
}
function latest_birthday() { return (new DateTime('today'))->modify('-' . MIN_AGE_YEARS . ' years')->format('Y-m-d'); }
function earliest_birthday() { return (new DateTime('today'))->modify('-' . MAX_AGE_YEARS . ' years')->format('Y-m-d'); }
