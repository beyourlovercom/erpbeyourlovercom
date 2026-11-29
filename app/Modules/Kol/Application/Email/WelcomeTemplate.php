<?php

namespace App\Modules\Kol\Application\Email;

use Illuminate\Validation\ValidationException;

final class WelcomeTemplate
{
    public const SUBJECT = 'Congratulations! Your Affiliate Account Is Ready @BeYourLover';

    public const REQUIRED = ['user_name', 'initial_password', 'coupon_code', 'referral_rate', 'referral_url', 'login_url'];

    public static function defaults(): array
    {
        return ['enabled' => true, 'delay_minutes' => 60, 'subject' => self::SUBJECT, 'body' => file_get_contents(resource_path('content/email/kol-welcome.html'))];
    }

    public static function validate(array $data): array
    {
        $body = $data['body'];
        $subject = $data['subject'];
        preg_match_all('/\{([^{}]+)\}/', $body, $matches);
        $allowed = [...self::REQUIRED, 'name'];
        $invalid = array_diff(self::REQUIRED, $matches[1]) || array_diff($matches[1], $allowed)
            || preg_match('/[{}]/', preg_replace('/\{[^{}]+\}/', '', $body))
            || preg_match('/[\r\n{}<>]/', $subject)
            || strlen($body) > 20000 || strlen($subject) > 250;
        // Strict fragment grammar: no images, executable markup, event handlers, arbitrary links or CSS URLs.
        preg_match_all('/<[^>]*>/', $body, $tags);
        foreach ($tags[0] as $tag) {
            if (! preg_match('~^</?(?:div|p|strong|b|em|i|span|a|br|ul|ol|li)(?:\s|/?>)~i', $tag)
                || preg_match('/\{(?!login_url\}|referral_url\})/', $tag)) {
                $invalid = true;
                break;
            }
            $rest = preg_replace('~^</?[a-z]+|/?>$~i', '', $tag);
            $rest = preg_replace('~\s+href="\{(?:login_url|referral_url)\}"~i', '', $rest);
            $rest = preg_replace('~\s+style="[a-zA-Z0-9#.,:; %\-]+"~i', '', $rest);
            if (trim($rest) !== '') {
                $invalid = true;
                break;
            }
        }
        if (preg_match('/[<>]/', preg_replace('/<[^>]*>/', '', $body))) {
            $invalid = true;
        }
        if ($invalid) {
            throw ValidationException::withMessages(['body' => '仅允许轻量 HTML 和已支持变量；必须包含用户名、密码、优惠码、佣金、登录和推广链接，禁止在 HTML 属性中插入密码。']);
        }

        return $data;
    }
}
