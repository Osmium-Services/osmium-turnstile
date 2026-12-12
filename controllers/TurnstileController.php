<?php

declare(strict_types=1);

namespace Osmium\Services\Turnstile\Controllers;

use Osmium\Core\Library\OsmiumPDO;
use Osmium\Modules\Admin\Core\AdminController;
use Osmium\Services\Turnstile\Models\TurnstileConfig;
use Osmium\Services\Turnstile\Models\TurnstileStats;

/**
 * Cloudflare Turnstile settings controller - full-page form POST/redirect,
 * same shape as AnalyticsController.
 *
 * Routes:
 *   - index() → /admin/settings/turnstile/  (GET shows the form, POST saves it)
 */
class TurnstileController extends AdminController
{
    private const CONFIG_FILE_PATH = 'app/config/services/turnstile.json.php';

    public function index(): void
    {
        $isPost = $this->isPost();
        if ($isPost) $this->handleSubmit();

        $this->data['admin']['config']['turnstile'] = (array) TurnstileConfig::get();
        $this->data['admin']['checkSummary'] = $this->checkSummary();
        $this->data['admin']['settingsSaved'] = $_SESSION['turnstile_settings_saved'] ?? false;
        $this->data['admin']['settingsError'] = $_SESSION['turnstile_settings_error'] ?? false;
        unset($_SESSION['turnstile_settings_saved'], $_SESSION['turnstile_settings_error']);

        $this->setView('turnstile/index.phtml');
    }

    /** @return array<string, array<string, int>> the last 30 days of checks: form => outcome => count */
    private function checkSummary(): array
    {
        $summary = [];

        try {
            $stats = new TurnstileStats($this->database());
            $stats->purgeOld();
            foreach ($stats->summary(30) as $row) $summary[$row['form']][$row['outcome']] = (int) $row['total'];
        } catch (\Throwable $e) {
            \error_log('Turnstile stats unavailable: ' . $e->getMessage());
        }

        return $summary;
    }

    private function handleSubmit(): void
    {
        $csrfValid = $this->admin->auth->validateCsrf();
        if (!$csrfValid) {
            $_SESSION['turnstile_settings_error'] = 'Invalid form submission. Please try again.';
            $this->redirect('settings/turnstile/');
        }

        $enabled = isset($_POST['enabled']);
        $siteKey = \trim($_POST['site_key'] ?? '');

        $postedSecretKey = \trim($_POST['secret_key'] ?? '');
        $secretKey = $postedSecretKey === '' ? (string) (TurnstileConfig::get()->secretKey ?? '') : $postedSecretKey;

        $enabledWithoutSecret = $enabled && $secretKey === '';
        if ($enabledWithoutSecret) {
            $_SESSION['turnstile_settings_error'] = 'Enter the secret key before switching Turnstile on, otherwise forms would not be protected.';
            $this->redirect('settings/turnstile/');
        }

        $this->saveConfig($enabled, $siteKey, $secretKey);

        $this->admin->model->changelog->log(
            description: 'Updated Turnstile settings',
            recordType: 'settings',
        );

        TurnstileConfig::clearCache();

        $_SESSION['turnstile_settings_saved'] = true;
        $this->redirect('settings/turnstile/');
    }

    private function saveConfig(bool $enabled, string $siteKey, string $secretKey): void
    {
        $configExists = \file_exists(self::CONFIG_FILE_PATH);
        if (!$configExists) $this->ensureConfigDirectoryExists();

        $newJson = \json_encode(
            value: ['turnstile' => [
                'enabled' => $enabled,
                'siteKey' => $siteKey,
                'secretKey' => $secretKey,
            ]],
            flags: JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        \file_put_contents(self::CONFIG_FILE_PATH, "<?php exit(); ?>\n" . $newJson . "\n");
    }

    private function ensureConfigDirectoryExists(): void
    {
        $dir = \dirname(self::CONFIG_FILE_PATH);
        $alreadyExists = \is_dir($dir);
        if (!$alreadyExists) \mkdir(directory: $dir, permissions: 0755, recursive: true);
    }

    private function isPost(): bool
    {
        return $_SERVER['REQUEST_METHOD'] === 'POST';
    }

    private function database(): OsmiumPDO
    {
        $database = $this->osmium->dataSource;
        $isMissing = $database === null;
        if ($isMissing) {
            throw new \LogicException('Database is not available.');
        }

        return $database;
    }
}
