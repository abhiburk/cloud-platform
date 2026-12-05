<?php

declare(strict_types=1);

namespace Modules\Site\Application;

use Closure;
use Illuminate\Http\Request;
use Locale;

/**
 * Who may sign up (docs/PLATFORM_SETTINGS_PLAN.md §4–5), from Settings → Sign-up and access: blocked email domains
 * (disposable providers by default; subdomains too), "business email only", and the countries served. Applied at
 * sign-up, email change, team invitations and billing setup; people already here are never cut off.
 */
final readonly class SignUpRules
{
    /** Popular disposable / temporary email providers: the default blocklist (staff add or remove). */
    public const array DISPOSABLE_DOMAINS = [
        '10minutemail.com', '10minutemail.net', '20minutemail.com', '33mail.com', 'anonaddy.me', 'burnermail.io', 'byom.de', 'mohmal.com', 'mytemp.email', 'deadaddress.com',
        'discard.email', 'dispostable.com', 'dropmail.me', 'emailondeck.com', 'emailfake.com', 'emailnax.com', 'emltmp.com', 'fakeinbox.com', 'fakemail.net', 'fakemailgenerator.com',
        'getairmail.com', 'getnada.com', 'gettempmail.com', 'guerrillamail.biz', 'guerrillamail.com', 'guerrillamail.de', 'guerrillamail.info', 'guerrillamail.net', 'guerrillamail.org', 'guerrillamailblock.com',
        'grr.la', 'harakirimail.com', 'inboxbear.com', 'inboxkitten.com', 'incognitomail.org', 'instantemailaddress.com', 'jetable.org', 'kasmail.com', 'linshiyouxiang.net', 'mail-temp.com',
        'mail.tm', 'mail7.io', 'mailcatch.com', 'maildrop.cc', 'mailinator.com', 'mailinator.net', 'mailinator2.com', 'mailnesia.com', 'mailpoof.com', 'mailsac.com',
        'mailtemp.net', 'mailtothis.com', 'mintemail.com', 'moakt.com', 'mt2015.com', 'mvrht.net', 'mytrashmail.com', 'nada.email', 'nowmymail.com', 'one-time.email',
        'owlymail.com', 'pokemail.net', 'sharklasers.com', 'spam4.me', 'spambox.us', 'spamgourmet.com', 'spamex.com', 'spoofmail.de', 'tempail.com', 'tempinbox.com',
        'tempm.com', 'tempmail.com', 'tempmail.dev', 'tempmail.net', 'tempmail.plus', 'tempmailaddress.com', 'tempmailo.com', 'tempr.email', 'temp-mail.io', 'temp-mail.org',
        'tempmail.ninja', 'throwawaymail.com', 'tmail.ws', 'tmailor.com', 'tmpmail.net', 'tmpmail.org', 'trash-mail.com', 'trashmail.com', 'trashmail.de', 'trashmail.net',
        'trbvm.com', 'wegwerfmail.de', 'yopmail.com', 'yopmail.fr', 'yopmail.net', 'zetmail.com', 'zippymail.info', 'cool.fr.nf', 'jourrapide.com', 'armyspy.com',
    ];

    /** Free email providers, blocked when "business email only" is on. */
    public const array FREE_PROVIDERS = [
        'gmail.com', 'googlemail.com', 'yahoo.com', 'yahoo.co.in', 'yahoo.co.uk', 'ymail.com', 'outlook.com', 'hotmail.com', 'live.com', 'msn.com',
        'icloud.com', 'me.com', 'mac.com', 'aol.com', 'proton.me', 'protonmail.com', 'zohomail.com', 'zohomail.in', 'gmx.com', 'gmx.net',
        'mail.com', 'yandex.com', 'yandex.ru', 'rediffmail.com', 'qq.com', '163.com', '126.com', 'tutanota.com', 'fastmail.com', 'hey.com',
    ];

    public function __construct(private Settings $settings) {}

    /** Why this address may not be used, or null when it may. */
    public function emailRefusal(string $email): ?string
    {
        $domain = mb_strtolower(trim((string) substr($email, (int) strrpos($email, '@') + 1)));
        if ($domain === '') {
            return null;
        }
        $matches = static fn (array $list): bool => array_filter($list, static fn (mixed $b): bool => is_string($b) && $b !== '' && ($domain === mb_strtolower($b) || str_ends_with($domain, '.'.mb_strtolower($b)))) !== [];
        $blocked = $this->settings->get('signup.blocked_domains');
        if (is_array($blocked) && $matches($blocked)) {
            return "Please use another email address: addresses at {$domain} can't be used here.";
        }
        if ($this->settings->get('signup.business_email_only') === true && $matches(self::FREE_PROVIDERS)) {
            return 'Please use your work email address.';
        }

        return null;
    }

    /** A validation rule refusing blocked addresses. */
    public function emailRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && ($reason = $this->emailRefusal($value)) !== null) {
                $fail($reason);
            }
        };
    }

    /** Why this country isn't served (the staff's wording), or null when it is. */
    public function countryRefusal(?string $code): ?string
    {
        $code = strtoupper((string) $code);
        $mode = $this->settings->get('signup.countries_mode');
        $list = array_map(static fn (mixed $c): string => strtoupper((string) $c), (array) $this->settings->get('signup.countries'));
        $served = match ($mode) {
            'allow' => in_array($code, $list, true),
            'block' => ! in_array($code, $list, true),
            default => true,
        };

        return $served ? null : str_replace('{country}', self::countryName($code), (string) $this->settings->get('signup.country_message'));
    }

    /** The visitor's country from Cloudflare's header, when that check is on (unknown and Tor: no answer). */
    public function visitorCountry(Request $request): ?string
    {
        $code = strtoupper((string) $request->header('CF-IPCountry'));

        return $this->settings->get('signup.check_ip_country') === true && preg_match('/^[A-Z]{2}$/', $code) === 1 && ! in_array($code, ['XX', 'T1'], true) ? $code : null;
    }

    /** A validation rule refusing countries not served. */
    public function countryRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && ($reason = $this->countryRefusal($value)) !== null) {
                $fail($reason);
            }
        };
    }

    public static function countryName(string $code): string
    {
        $name = class_exists(Locale::class) ? (string) Locale::getDisplayRegion('-'.$code, 'en') : '';

        return $name !== '' && $name !== $code ? $name : $code;
    }

    /** @return array<string, string> ISO code => English name, for the admin's country lists */
    public static function countries(): array
    {
        $codes = 'AD AE AF AG AI AL AM AO AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BW BY BZ CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GT GU GW GY HK HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE JM JO JP KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO RS RU RW SA SB SC SD SE SG SH SI SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS YE YT ZA ZM ZW';
        $list = [];
        foreach (explode(' ', $codes) as $code) {
            $list[$code] = self::countryName($code);
        }
        asort($list);

        return $list;
    }
}
