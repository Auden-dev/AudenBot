<?php
declare(strict_types=1);

namespace App\Validators;

final class InputValidator
{
    public const VALID_PROVIDERS = ['none', 'gemini', 'openai', 'anthropic', 'ollama'];
    public const VALID_CATEGORIES = ['faq', 'service', 'product', 'policy', 'guide'];
    public const VALID_CONV_STATUSES = ['active', 'resolved_logic', 'escalated_ai', 'human_required', 'human_active', 'closed'];
    public const VALID_FONTS = ['DM Sans', 'Plus Jakarta Sans', 'Inter', 'Roboto', 'Merriweather', 'JetBrains Mono', 'system-ui'];
    public const VALID_RADII = ['rounded', 'soft', 'square'];
    public const VALID_POSITIONS = ['right', 'left'];
    public const VALID_CHATBOT_STATUSES = ['active', 'inactive', 'maintenance'];
    public const VALID_AI_MODES = ['none', 'byok', 'included', 'both'];
    public const VALID_BILLING_PREFS = ['auto', 'byok', 'included'];
    public const VALID_SUBSCRIPTION_STATUSES = [
        'active',
        'trial',
        'pending_activation',
        'suspended',
        'expired',
        'canceled',
        'revoked',
    ];
    public const VALID_INTENT_ACTIONS = ['reply', 'handoff', 'capture_contact', 'webhook'];

    public static function cleanString(mixed $value, int $maxLength = 500): string
    {
        if (!is_string($value) && !is_numeric($value)) {
            return '';
        }
        $trimmed = trim((string) $value);
        if ($maxLength > 0 && mb_strlen($trimmed, 'UTF-8') > $maxLength) {
            return mb_substr($trimmed, 0, $maxLength, 'UTF-8');
        }
        return $trimmed;
    }

    public static function slugify(string $raw, string $fallback = 'item'): string
    {
        $map = [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
            'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u', 'Ü' => 'u', 'Ñ' => 'n',
        ];
        $ascii = strtr($raw, $map);
        $lower = strtolower($ascii);
        $slug = preg_replace('/[^a-z0-9]+/', '-', $lower) ?? '';
        $slug = trim($slug, '-');
        return $slug !== '' ? substr($slug, 0, 72) : $fallback;
    }

    public static function isValidProvider(mixed $provider): bool
    {
        return is_string($provider) && in_array($provider, self::VALID_PROVIDERS, true);
    }

    public static function isValidCategory(mixed $category): bool
    {
        return is_string($category) && in_array($category, self::VALID_CATEGORIES, true);
    }

    public static function isValidConversationStatus(mixed $status): bool
    {
        return is_string($status) && in_array($status, self::VALID_CONV_STATUSES, true);
    }

    public static function isValidChatbotStatus(mixed $status): bool
    {
        return is_string($status) && in_array($status, self::VALID_CHATBOT_STATUSES, true);
    }

    public static function isValidAiMode(mixed $mode): bool
    {
        return is_string($mode) && in_array($mode, self::VALID_AI_MODES, true);
    }

    public static function isValidBillingPreference(mixed $pref): bool
    {
        return is_string($pref) && in_array($pref, self::VALID_BILLING_PREFS, true);
    }

    public static function isValidSubscriptionStatus(mixed $status): bool
    {
        return is_string($status) && in_array($status, self::VALID_SUBSCRIPTION_STATUSES, true);
    }

    public static function isValidIntentAction(mixed $action): bool
    {
        return is_string($action) && in_array($action, self::VALID_INTENT_ACTIONS, true);
    }

    public static function isValidHexColor(mixed $color): bool
    {
        return is_string($color) && (bool) preg_match('/^#[0-9a-fA-F]{6}$/', $color);
    }

    public static function isValidFont(mixed $font): bool
    {
        return is_string($font) && in_array($font, self::VALID_FONTS, true);
    }

    public static function isValidBorderRadius(mixed $radius): bool
    {
        return is_string($radius) && in_array($radius, self::VALID_RADII, true);
    }

    public static function isValidLauncherPosition(mixed $pos): bool
    {
        return is_string($pos) && in_array($pos, self::VALID_POSITIONS, true);
    }

    public static function isValidEmail(mixed $email): bool
    {
        return is_string($email) && filter_var(trim($email), FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * Valida que el logo sea vacío, una URL HTTPS segura o una imagen base64 PNG/JPEG/WEBP (sin SVG por seguridad).
     */
    public static function validateLogoUrl(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim($value);
        if ($trimmed === '') {
            return '';
        }
        if (str_starts_with($trimmed, 'https://')) {
            if (strlen($trimmed) <= 500 && filter_var($trimmed, FILTER_VALIDATE_URL) !== false) {
                return $trimmed;
            }
            return null;
        }
        if (preg_match('/^data:image\/(png|jpeg|webp);base64,([A-Za-z0-9+\/=]+)$/', $trimmed, $m)) {
            $raw = base64_decode($m[2], true);
            if ($raw === false || strlen($raw) === 0 || strlen($raw) > 300 * 1024) {
                return null;
            }
            $info = @getimagesizefromstring($raw);
            if ($info === false || !in_array($info['mime'] ?? '', ['image/png', 'image/jpeg', 'image/webp'], true)) {
                return null;
            }
            return $trimmed;
        }
        return null;
    }

    public static function parseStringList(mixed $input): array
    {
        if (is_array($input)) {
            $items = array_map(static fn ($v) => trim((string) $v), $input);
        } elseif (is_string($input)) {
            $items = array_map('trim', explode(',', $input));
        } else {
            return [];
        }
        return array_values(array_filter($items, static fn (string $v): bool => $v !== ''));
    }

    public static function sanitizeBusinessHours(mixed $input): array
    {
        if (!is_array($input)) {
            return ['enabled' => false, 'timezone' => 'UTC', 'schedule' => []];
        }
        $enabled = (bool) ($input['enabled'] ?? false);
        $tz = self::cleanString($input['timezone'] ?? 'UTC', 64) ?: 'UTC';
        if (!in_array($tz, timezone_identifiers_list(), true)) {
            $tz = 'UTC';
        }
        $days = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
        $rawSched = is_array($input['schedule'] ?? null) ? $input['schedule'] : [];
        $schedule = [];
        foreach ($days as $day) {
            $entry = is_array($rawSched[$day] ?? null) ? $rawSched[$day] : [];
            $start = self::cleanString($entry['start'] ?? '09:00', 8);
            $end = self::cleanString($entry['end'] ?? '18:00', 8);
            if (!preg_match('/^\d{2}:\d{2}$/', $start)) {
                $start = '09:00';
            }
            if (!preg_match('/^\d{2}:\d{2}$/', $end)) {
                $end = '18:00';
            }
            $schedule[$day] = [
                'enabled' => (bool) ($entry['enabled'] ?? in_array($day, ['mon', 'tue', 'wed', 'thu', 'fri'], true)),
                'start' => $start,
                'end' => $end,
            ];
        }
        return [
            'enabled' => $enabled,
            'timezone' => $tz,
            'schedule' => $schedule,
        ];
    }

    public static function sanitizeHandoffContact(mixed $input): array
    {
        if (!is_array($input)) {
            return [];
        }
        return [
            'email' => self::cleanString($input['email'] ?? '', 180),
            'phone' => self::cleanString($input['phone'] ?? '', 40),
            'whatsapp' => self::cleanString($input['whatsapp'] ?? '', 40),
            'url' => self::cleanString($input['url'] ?? '', 300),
            'note' => self::cleanString($input['note'] ?? '', 300),
        ];
    }

    /**
     * Valida que una URL de webhook sea HTTPS/HTTP válida y bloquea destinos internos/loopback (protección SSRF).
     */
    public static function isSafeWebhookUrl(string $url): bool
    {
        if ($url === '') {
            return true;
        }
        $parts = parse_url($url);
        if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return false;
        }
        $host = strtolower($parts['host']);
        $blockedHosts = ['localhost', '127.0.0.1', '0.0.0.0', '::1', '169.254.169.254', 'metadata.google.internal'];
        if (in_array($host, $blockedHosts, true)) {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $isPublic = filter_var(
                $host,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            );
            return $isPublic !== false;
        }
        return true;
    }
}
