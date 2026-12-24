<?php

namespace App\Support;

/**
 * Takes credentials out of a text before it leaves this server for the
 * monitoring. The patterns are those of the nyoncode/laravel-nyoncode-monitor
 * package and of the monitoring server (which cleans once more): a change
 * belongs to all three. Only here: the query of a Laravel database error, as
 * the sites' logs have it with the values filled in.
 */
final class Scrubber
{
    private const PATTERNS = [
        // to the end: a value may contain anything, a closing bracket too
        '~(\((?:Connection: [^\r\n]{0,500}?, )?SQL: ).*~s' => '$1[skryto])',
        // name:password@ in an address, then its parameters
        '~(://)[^\s/@]++@~' => '$1',
        '~https?://[^\s?#"\']++(?![?#])(*SKIP)(*FAIL)|(https?://[^\s?#"\']++)[^\s"\']++~i' => '$1?[skryto]',
        '~\b(Bearer|Basic)\s{1,20}[\w.+/=-]+~i' => '$1 [skryto]',
        // name, separator and value: in escaped quotes, in quotes, or a plain
        // word; what cannot be read for certain is hidden to the end
        '~((?:password|passwd|secret|token|api[_-]?key|authorization)[\w-]{0,64}(?:\\\\*["\'`]?\s{0,20}(?:=>|[=:])\s{0,20}|\s{1,20}(?=["\'])))'
            .'(?:(?<quote>\\\\*+["\'])[^"\'\\\\]*+\k<quote>(?=[\s,;)\]}&]|$)|\\\\*+["\'].*|[^\s"\'&]++(?:["\'].*)?)~is' => '$1[skryto]',
        '~(gh[a-z]_|github_pat_|nyon_sk_|nyon_mon_|whsec_|sk_live_|sk_test_)\w+~' => '$1[skryto]',
        // values databases quote in their errors, with a piece of the query
        '~(Duplicate entry )\'.*?(?:\'(?= for key)|$)~s' => '$1[skryto]',
        '~(Key \([^)]{0,500}\)=)\(.*?(?:\)(?= already exists| is not present| is still referenced)|$)~s' => '$1([skryto])',
        '~(Failing row contains )\(.*~s' => '$1([skryto])',
        '~((?:invalid input (?:syntax|value) for [^:]{1,100}|Incorrect [\w ]{1,50} value|Truncated incorrect [\w ]{1,50} value): )'
            .'(?:".*?(?:"(?=\s*(?:$|\R|LINE \d|CONTEXT:|DETAIL:|\())|$)|\'.*?(?:\'(?= for column|\s*(?:$|\())|$))~s' => '$1[skryto]',
        '~(DETAIL:\s{1,20}Token )".*?(?:"(?= is invalid)|$)~s' => '$1[skryto]',
        '~(CONTEXT:\s{1,20}JSON data, line \d+: ).*?(?=\R|\(SQL:|\(Connection:|$)~s' => '$1[skryto]',
        '~(to use near )\'.*?(?:\'(?= at line)|$)~s' => '$1[skryto]',
        '~[\w.+-]{1,64}+@(?:[\w-]{1,63}\.){1,8}[a-z]{2,}~i' => '[e-mail]',
    ];

    public static function clean(?string $text, int $limit): ?string
    {
        if ($text === null || trim($text) === '') {
            return null;
        }
        $text = mb_scrub($text);
        // A long text is cut first so that the patterns stay fast; the word at
        // the cut goes too, half a secret would not be recognised.
        if (mb_strlen($text) > $limit * 4) {
            $text = rtrim(mb_substr($text, 0, $limit * 4), "\x21..\x7E\x80..\xFF") ?: '[skryto]';
        }
        foreach (self::PATTERNS as $pattern => $replacement) {
            $text = preg_replace($pattern, $replacement, $text) ?? '[skryto]';
        }

        return mb_substr(trim($text), 0, $limit);
    }
}
