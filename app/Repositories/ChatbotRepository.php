<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use PDO;

final class ChatbotRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function listByProjectIds(array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($projectIds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT * FROM chatbots WHERE project_id IN ({$placeholders}) ORDER BY created_at ASC"
        );
        $stmt->execute(array_values($projectIds));
        return array_map([$this, 'mapRow'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function countByTenant(string $tenantId): int
    {
        $stmt = $this->db->pdo()->prepare('SELECT COUNT(*) FROM chatbots WHERE tenant_id = :tid');
        $stmt->execute([':tid' => $tenantId]);
        return (int) $stmt->fetchColumn();
    }

    public function findBySlugOrId(string $slugOrId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT * FROM chatbots WHERE LOWER(slug) = LOWER(:val) OR id = :val2 LIMIT 1'
        );
        $stmt->execute([':val' => trim($slugOrId), ':val2' => trim($slugOrId)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->mapRow($row) : null;
    }

    public function findByIdAndProject(string $id, string $projectId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT * FROM chatbots WHERE id = :id AND project_id = :project_id LIMIT 1'
        );
        $stmt->execute([':id' => $id, ':project_id' => $projectId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->mapRow($row) : null;
    }

    public function slugExists(string $slug): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT 1 FROM chatbots WHERE slug = :slug LIMIT 1');
        $stmt->execute([':slug' => $slug]);
        return (bool) $stmt->fetchColumn();
    }

    public function create(array $bot): array
    {
        $status = (string) ($bot['status'] ?? (!empty($bot['isActive'] ?? true) ? 'active' : 'inactive'));
        $isActive = $status === 'active';

        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO chatbots (
                id, tenant_id, project_id, slug, name, subtitle, description, welcome_message, placeholder_text,
                fallback_message, off_hours_message, maintenance_message,
                primary_color, accent_color, box_bg_color, panel_bg_color, bot_bubble_color, bot_text_color, user_text_color,
                font_family, border_radius, launcher_position, logo_url, personality, system_prompt,
                ai_enabled, ai_provider, ai_model, ai_billing_preference, temperature, max_tokens,
                logic_threshold, rag_top_k, max_history_messages, rate_limit_per_minute,
                business_hours_json, handoff_contact_json, quick_buttons_json, status, is_active, created_at
             ) VALUES (
                :id, :tenant_id, :project_id, :slug, :name, :subtitle, :description, :welcome_message, :placeholder_text,
                :fallback_message, :off_hours_message, :maintenance_message,
                :primary_color, :accent_color, :box_bg_color, :panel_bg_color, :bot_bubble_color, :bot_text_color, :user_text_color,
                :font_family, :border_radius, :launcher_position, :logo_url, :personality, :system_prompt,
                :ai_enabled, :ai_provider, :ai_model, :ai_billing_preference, :temperature, :max_tokens,
                :logic_threshold, :rag_top_k, :max_history_messages, :rate_limit_per_minute,
                :business_hours_json, :handoff_contact_json, :quick_buttons_json, :status, :is_active, :created_at
             )'
        );
        $stmt->execute([
            ':id' => $bot['id'],
            ':tenant_id' => $bot['tenantId'] ?? null,
            ':project_id' => $bot['projectId'],
            ':slug' => $bot['slug'],
            ':name' => $bot['name'],
            ':subtitle' => $bot['subtitle'] ?? 'En línea',
            ':description' => $bot['description'] ?? '',
            ':welcome_message' => $bot['welcomeMessage'],
            ':placeholder_text' => $bot['placeholderText'] ?? 'Escribe tu consulta...',
            ':fallback_message' => $bot['fallbackMessage'] ?? '',
            ':off_hours_message' => $bot['offHoursMessage'] ?? '',
            ':maintenance_message' => $bot['maintenanceMessage'] ?? 'El asistente se encuentra en mantenimiento temporal. Intenta nuevamente en unos minutos.',
            ':primary_color' => $bot['primaryColor'] ?? '#2563EB',
            ':accent_color' => $bot['accentColor'] ?? '#0F172A',
            ':box_bg_color' => $bot['boxBgColor'] ?? '#F8FAFC',
            ':panel_bg_color' => $bot['panelBgColor'] ?? '#FFFFFF',
            ':bot_bubble_color' => $bot['botBubbleColor'] ?? '#FFFFFF',
            ':bot_text_color' => $bot['botTextColor'] ?? '#0F172A',
            ':user_text_color' => $bot['userTextColor'] ?? '#FFFFFF',
            ':font_family' => $bot['fontFamily'] ?? 'DM Sans',
            ':border_radius' => $bot['borderRadius'] ?? 'rounded',
            ':launcher_position' => $bot['launcherPosition'] ?? 'right',
            ':logo_url' => $bot['logoUrl'] ?? '',
            ':personality' => $bot['personality'] ?? '',
            ':system_prompt' => $bot['systemPrompt'] ?? '',
            ':ai_enabled' => $this->db->boolParam((bool) ($bot['aiEnabled'] ?? true)),
            ':ai_provider' => $bot['aiProvider'] ?? 'gemini',
            ':ai_model' => $bot['aiModel'] ?? 'gemini-4-hydrogen',
            ':ai_billing_preference' => $bot['aiBillingPreference'] ?? 'auto',
            ':temperature' => (float) ($bot['temperature'] ?? 0.40),
            ':max_tokens' => (int) ($bot['maxTokens'] ?? 800),
            ':logic_threshold' => (float) ($bot['logicThreshold'] ?? 0.45),
            ':rag_top_k' => (int) ($bot['ragTopK'] ?? 3),
            ':max_history_messages' => (int) ($bot['maxHistoryMessages'] ?? 6),
            ':rate_limit_per_minute' => (int) ($bot['rateLimitPerMinute'] ?? 30),
            ':business_hours_json' => json_encode($bot['businessHours'] ?? [], JSON_UNESCAPED_UNICODE),
            ':handoff_contact_json' => json_encode($bot['handoffContact'] ?? [], JSON_UNESCAPED_UNICODE),
            ':quick_buttons_json' => json_encode($bot['quickButtons'] ?? [], JSON_UNESCAPED_UNICODE),
            ':status' => $status,
            ':is_active' => $this->db->boolParam($isActive),
            ':created_at' => $bot['createdAt'],
        ]);
        return $this->findBySlugOrId($bot['id']) ?? $bot;
    }

    public function update(string $id, array $fields): ?array
    {
        $bot = $this->findBySlugOrId($id);
        if (!$bot) {
            return null;
        }
        $merged = array_merge($bot, $fields);
        if (array_key_exists('status', $fields)) {
            $merged['isActive'] = $fields['status'] === 'active';
        } elseif (array_key_exists('isActive', $fields)) {
            $merged['status'] = $fields['isActive'] ? 'active' : 'inactive';
        }

        $stmt = $this->db->pdo()->prepare(
            'UPDATE chatbots SET
                name = :name,
                subtitle = :subtitle,
                description = :description,
                welcome_message = :welcome_message,
                placeholder_text = :placeholder_text,
                fallback_message = :fallback_message,
                off_hours_message = :off_hours_message,
                maintenance_message = :maintenance_message,
                primary_color = :primary_color,
                accent_color = :accent_color,
                box_bg_color = :box_bg_color,
                panel_bg_color = :panel_bg_color,
                bot_bubble_color = :bot_bubble_color,
                bot_text_color = :bot_text_color,
                user_text_color = :user_text_color,
                font_family = :font_family,
                border_radius = :border_radius,
                launcher_position = :launcher_position,
                logo_url = :logo_url,
                personality = :personality,
                system_prompt = :system_prompt,
                ai_enabled = :ai_enabled,
                ai_provider = :ai_provider,
                ai_model = :ai_model,
                ai_billing_preference = :ai_billing_preference,
                temperature = :temperature,
                max_tokens = :max_tokens,
                logic_threshold = :logic_threshold,
                business_hours_json = :business_hours_json,
                handoff_contact_json = :handoff_contact_json,
                quick_buttons_json = :quick_buttons_json,
                status = :status,
                is_active = :is_active
             WHERE id = :id AND project_id = :project_id'
        );
        $stmt->execute([
            ':name' => $merged['name'],
            ':subtitle' => $merged['subtitle'],
            ':description' => $merged['description'],
            ':welcome_message' => $merged['welcomeMessage'],
            ':placeholder_text' => $merged['placeholderText'],
            ':fallback_message' => $merged['fallbackMessage'],
            ':off_hours_message' => $merged['offHoursMessage'],
            ':maintenance_message' => $merged['maintenanceMessage'],
            ':primary_color' => $merged['primaryColor'],
            ':accent_color' => $merged['accentColor'],
            ':box_bg_color' => $merged['boxBgColor'],
            ':panel_bg_color' => $merged['panelBgColor'],
            ':bot_bubble_color' => $merged['botBubbleColor'],
            ':bot_text_color' => $merged['botTextColor'],
            ':user_text_color' => $merged['userTextColor'],
            ':font_family' => $merged['fontFamily'],
            ':border_radius' => $merged['borderRadius'],
            ':launcher_position' => $merged['launcherPosition'],
            ':logo_url' => $merged['logoUrl'],
            ':personality' => $merged['personality'],
            ':system_prompt' => $merged['systemPrompt'],
            ':ai_enabled' => $this->db->boolParam((bool) $merged['aiEnabled']),
            ':ai_provider' => $merged['aiProvider'],
            ':ai_model' => $merged['aiModel'],
            ':ai_billing_preference' => $merged['aiBillingPreference'],
            ':temperature' => (float) $merged['temperature'],
            ':max_tokens' => (int) $merged['maxTokens'],
            ':logic_threshold' => (float) $merged['logicThreshold'],
            ':business_hours_json' => json_encode($merged['businessHours'], JSON_UNESCAPED_UNICODE),
            ':handoff_contact_json' => json_encode($merged['handoffContact'], JSON_UNESCAPED_UNICODE),
            ':quick_buttons_json' => json_encode($merged['quickButtons'], JSON_UNESCAPED_UNICODE),
            ':status' => $merged['status'],
            ':is_active' => $this->db->boolParam((bool) $merged['isActive']),
            ':id' => $bot['id'],
            ':project_id' => $bot['projectId'],
        ]);

        return $this->findBySlugOrId($bot['id']);
    }

    private function mapRow(array $row): array
    {
        $status = (string) ($row['status'] ?? (Database::toBool($row['is_active']) ? 'active' : 'inactive'));
        return [
            'id' => $row['id'],
            'tenantId' => $row['tenant_id'] ?? null,
            'slug' => $row['slug'],
            'projectId' => $row['project_id'],
            'name' => $row['name'],
            'subtitle' => ($row['subtitle'] ?? '') !== '' ? $row['subtitle'] : 'En línea',
            'description' => $row['description'] ?? '',
            'welcomeMessage' => $row['welcome_message'],
            'placeholderText' => $row['placeholder_text'] ?? 'Escribe tu consulta...',
            'fallbackMessage' => $row['fallback_message'] ?? '',
            'offHoursMessage' => $row['off_hours_message'] ?? '',
            'maintenanceMessage' => $row['maintenance_message'] ?? 'El asistente se encuentra en mantenimiento temporal. Intenta nuevamente en unos minutos.',
            'primaryColor' => $row['primary_color'] ?? '#2563EB',
            'accentColor' => $row['accent_color'] ?? '#0F172A',
            'boxBgColor' => $row['box_bg_color'] ?? '#F8FAFC',
            'panelBgColor' => $row['panel_bg_color'] ?? '#FFFFFF',
            'botBubbleColor' => $row['bot_bubble_color'] ?? '#FFFFFF',
            'botTextColor' => $row['bot_text_color'] ?? '#0F172A',
            'userTextColor' => $row['user_text_color'] ?? '#FFFFFF',
            'fontFamily' => $row['font_family'] ?? 'DM Sans',
            'borderRadius' => $row['border_radius'] ?? 'rounded',
            'launcherPosition' => $row['launcher_position'] ?? 'right',
            'logoUrl' => $row['logo_url'] ?? '',
            'personality' => $row['personality'] ?? '',
            'systemPrompt' => $row['system_prompt'] ?? '',
            'aiEnabled' => Database::toBool($row['ai_enabled']),
            'aiProvider' => $row['ai_provider'],
            'aiModel' => $row['ai_model'],
            'aiBillingPreference' => $row['ai_billing_preference'] ?? 'auto',
            'temperature' => (float) ($row['temperature'] ?? 0.40),
            'maxTokens' => (int) ($row['max_tokens'] ?? 800),
            'logicThreshold' => (float) $row['logic_threshold'],
            'ragTopK' => (int) $row['rag_top_k'],
            'maxHistoryMessages' => (int) $row['max_history_messages'],
            'rateLimitPerMinute' => (int) $row['rate_limit_per_minute'],
            'businessHours' => Database::decodeJson($row['business_hours_json'] ?? '{}', []),
            'handoffContact' => Database::decodeJson($row['handoff_contact_json'] ?? '{}', []),
            'quickButtons' => Database::decodeJson($row['quick_buttons_json'] ?? '[]', []),
            'status' => $status,
            'isActive' => $status === 'active',
            'createdAt' => $row['created_at'],
        ];
    }
}
