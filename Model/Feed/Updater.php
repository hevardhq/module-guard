<?php
declare(strict_types=1);

namespace Hevard\Guard\Model\Feed;

use Hevard\Guard\Model\RuleCompiler;
use Hevard\Guard\Model\RuleProvider;
use Hevard\Guard\Model\RuleSource\Bundled;
use Hevard\Guard\Plugin\RequestFilter;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * One check-in with the Hevard feed (API protocol 1): report, verify the signed manifest, install a new bundle.
 * Never throws: every failure keeps the current rules and is recorded for the admin.
 */
class Updater
{
    public const MODULE_VERSION = '1.0.0';
    public const PROTOCOL = 1;
    public const XML_PATH_URL = 'hevard_guard/feed/url';
    public const XML_PATH_KEY = 'hevard_guard/plus/license_key';
    public const LOCK = 'hevard_guard_feed';
    public const TOO_OLD = 'This Hevard Guard version is too old for the update server. Please update the module.';

    private const MAX_MANIFEST = 65536;
    private const MAX_BUNDLE = 2097152;
    private const MAX_STORE_URLS = 50;
    private const MAX_MESSAGES = 5;
    private const MAX_TEXT = 500;
    private const LEVELS = ['info', 'warning', 'critical'];
    private const MODES = ['block', 'log', 'off'];
    private const TEXT_FIELDS = ['title', 'cve', 'fixed_in'];

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly State $state,
        private readonly Signature $signature,
        private readonly Http $http,
        private readonly StoreManagerInterface $storeManager,
        private readonly ProductMetadataInterface $productMetadata,
        private readonly LockManagerInterface $lockManager,
        private readonly Bundled $bundled,
        private readonly RuleCompiler $compiler,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Checks in now. When is decided by the caller: the hourly cron (Cron\CheckIn), Check now, a key save or the CLI.
     */
    public function run(): Result
    {
        if (!$this->scopeConfig->isSetFlag(RequestFilter::XML_PATH_ENABLED)) {
            return new Result(Result::DISABLED, (string)__('Hevard Guard is turned off.'));
        }
        $now = time();
        if (!$this->lockManager->lock(self::LOCK, 0)) {
            return new Result(Result::BUSY, (string)__('A check is already running.'));
        }
        try {
            // Re-read under the lock: a run that just finished may have saved newer state.
            return $this->checkIn($now, $this->state->load());
        } finally {
            $this->lockManager->unlock(self::LOCK);
        }
    }

    private function checkIn(int $now, array $state): Result
    {
        $state['install_id'] ??= self::uuid4();
        try {
            $request = $this->request((string)$state['install_id']);
            // Lets the settings save tell a new key from the same key posted again (obscure fields always look changed).
            $state['key_hash'] = hash('sha256', (string)$request['license_key']);
            $url = rtrim((string)$this->scopeConfig->getValue(self::XML_PATH_URL), '/') . '/v1/check';
            $response = $this->http->request('POST', $url, json_encode($request, JSON_UNESCAPED_SLASHES), self::MAX_MANIFEST);
            if ($response['status'] !== 200) {
                throw new FeedException($response['status'] === 400
                    ? 'Update server rejected the request (HTTP 400).'
                    : sprintf('Update server answered HTTP %d.', $response['status']));
            }
            $payload = $this->payload($this->signature->verify($response['body']), $request);
            $installed = $this->installIfNew($payload['rules'], $state);

            $state['license'] = $payload['license'];
            $state['issued_at'] = $payload['issued_at'];
            $state['messages'] = $payload['messages'];
            $state['last_error'] = null;
            $state['last_success'] = $now;
            $result = new Result(Result::OK, $installed !== null
                ? (string)__('Rule update %1 installed.', $installed)
                : (string)__('Synced. You have the latest rule set for your plan.'));
        } catch (FeedException $e) {
            $result = $this->fail($state, $e->getMessage());
        } catch (\Throwable $e) {
            $this->logger->error('Hevard_Guard update check failed', ['exception' => $e]);
            $result = $this->fail($state, 'Update check failed, see var/log/hevard_guard.log');
        }
        $state['last_check'] = $now;
        $this->state->save($state);
        return $result;
    }

    private function fail(array &$state, string $message): Result
    {
        $state['last_error'] = $message;
        return new Result(Result::ERROR, $message);
    }

    /**
     * The Plus license key as the owner pasted it (trimmed), or null when empty. Magento's config reader already
     * decrypts it (Encrypted backend declared in config.xml), so it must not be decrypted again here.
     */
    public function licenseKey(): ?string
    {
        $key = trim((string)$this->scopeConfig->getValue(self::XML_PATH_KEY));
        return $key === '' ? null : $key;
    }

    private function request(string $installId): array
    {
        $urls = [];
        foreach ($this->storeManager->getStores(false) as $store) {
            $urls[] = (string)$store->getBaseUrl(UrlInterface::URL_TYPE_WEB, true);
        }
        return [
            'protocol' => self::PROTOCOL,
            'nonce' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),
            'install_id' => $installId,
            'license_key' => $this->licenseKey(),
            'store_urls' => array_slice(array_values(array_unique($urls)), 0, self::MAX_STORE_URLS),
            'module_version' => self::MODULE_VERSION,
            'rules_version' => $this->state->bundle()['version'],
            'bundled_rules_version' => $this->bundled->getVersion(),
            'magento' => [
                'version' => $this->productMetadata->getVersion(),
                'edition' => $this->productMetadata->getEdition(),
            ],
        ];
    }

    /**
     * Checks the signed payload against the request and the protocol 1 shapes (API §2.3).
     */
    private function payload(string $bytes, array $request): array
    {
        $payload = json_decode($bytes, true);
        if (!is_array($payload)) {
            throw new FeedException('Invalid response from the update server (payload).');
        }
        if (is_int($payload['protocol'] ?? null) && $payload['protocol'] > self::PROTOCOL) {
            throw new FeedException(self::TOO_OLD);
        }
        if (($payload['protocol'] ?? null) !== self::PROTOCOL
            || ($payload['nonce'] ?? null) !== $request['nonce']
            || ($payload['install_id'] ?? null) !== $request['install_id']
        ) {
            throw new FeedException('Update server response does not match this request.');
        }
        $rules = $payload['rules'] ?? null;
        $license = $payload['license'] ?? null;
        $valid = is_array($license) && is_string($license['status'] ?? null)
            && is_array($payload['messages'] ?? null)
            && ($rules === null || (is_array($rules)
                && is_string($rules['version'] ?? null) && $rules['version'] !== ''
                && is_string($rules['url'] ?? null) && Http::allowedUrl($rules['url'])
                && is_string($rules['sha256'] ?? null) && preg_match('/^[0-9a-f]{64}$/', $rules['sha256'])
                && is_string($rules['key_id'] ?? null) && is_string($rules['signature'] ?? null)
                && is_int($rules['size'] ?? null) && $rules['size'] >= 1 && $rules['size'] <= self::MAX_BUNDLE));
        if (!$valid) {
            throw new FeedException('Invalid response from the update server (unexpected fields).');
        }
        return [
            'rules' => $rules,
            'license' => [
                'status' => $license['status'],
                'plan' => self::optionalString($license['plan'] ?? null),
                'licensed_to' => self::optionalString($license['licensed_to'] ?? null),
                'expires_at' => self::optionalString($license['expires_at'] ?? null),
                'manage_url' => self::httpsOrNull($license['manage_url'] ?? null),
            ],
            'issued_at' => self::optionalString($payload['issued_at'] ?? null),
            'messages' => self::messages($payload['messages']),
        ];
    }

    /**
     * Downloads and installs the bundle when the manifest names a version other than the installed one.
     *
     * @return string|null the installed version, or null when nothing changed
     */
    private function installIfNew(?array $manifest, array &$state): ?string
    {
        $current = $this->state->bundle();
        if ($manifest === null || $manifest['version'] === $current['version']) {
            return null;
        }
        $bytes = $this->http->request('GET', $manifest['url'], null, $manifest['size'])['body'];
        if (strlen($bytes) !== $manifest['size']) {
            throw new FeedException('Rule bundle size does not match the update server manifest.');
        }
        if (!hash_equals($manifest['sha256'], hash('sha256', $bytes))) {
            throw new FeedException('Rule bundle checksum does not match the update server manifest.');
        }
        $this->signature->verifyRules($bytes, $manifest['key_id'], $manifest['signature']);
        $bundle = json_decode($bytes, true);
        if (!is_array($bundle) || !is_array($bundle['rules'] ?? null) || !array_is_list($bundle['rules'])) {
            throw new FeedException('Downloaded file is not a valid rule bundle.');
        }
        if (($bundle['rules_version'] ?? null) !== $manifest['version']) {
            throw new FeedException('Rule bundle version does not match the update server manifest.');
        }
        $rules = [];
        foreach ($bundle['rules'] as $rule) {
            if (!$this->usable($rule)) {
                $id = is_array($rule) ? ($rule['id'] ?? null) : null;
                $this->logger->warning('Hevard_Guard dropped feed rule', ['rule' => is_scalar($id) ? $id : null]);
                continue;
            }
            unset($rule['source']);
            $rules[] = $rule;
        }
        $state['changed_overrides'] = $this->changedOverrides($current['rules'], $rules, $state['changed_overrides']);
        $this->state->installBundle($manifest['version'], $manifest['sha256'], $rules);
        return $manifest['version'];
    }

    /**
     * A feed rule is kept only if it can never break the store: a broken rule would fail every request open
     * (Magento turns the compiler's warnings into exceptions) or, with a built-in id, silently replace a working rule.
     * "rev", when present, must be a non-negative integer.
     * "off" rules are kill switches and need no conditions; newer-schema rules are kept for a later module version.
     */
    private function usable(mixed $rule): bool
    {
        $id = is_array($rule) ? ($rule['id'] ?? null) : null;
        // custom-* ids belong to the owner's own rules.
        if (!is_string($id) || $id === '' || str_starts_with($id, 'custom-')) {
            return false;
        }
        if (!in_array($rule['mode'] ?? 'block', self::MODES, true) || !is_int($rule['schema'] ?? 1)) {
            return false;
        }
        if (array_key_exists('rev', $rule) && (!is_int($rule['rev']) || $rule['rev'] < 0)) {
            return false;
        }
        foreach (self::TEXT_FIELDS as $field) {
            if (isset($rule[$field]) && !is_string($rule[$field])) {
                return false;
            }
        }
        if (($rule['mode'] ?? 'block') === 'off' || ($rule['schema'] ?? 1) > RuleProvider::SCHEMA_VERSION) {
            return true;
        }
        set_error_handler(static function (int $severity, string $message): bool {
            throw new \ErrorException($message, 0, $severity);
        });
        try {
            return $this->compiler->compile([$rule])['dropped'] === [];
        } catch (\Throwable $e) {
            return false;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Owner-overridden ids whose copy in effect (RuleProvider::resolve) differs after the update.
     */
    private function changedOverrides(array $oldRules, array $newRules, array $flagged): array
    {
        $overridden = array_merge(
            $this->idList(RuleProvider::XML_PATH_DISABLED),
            $this->idList(RuleProvider::XML_PATH_LOG_ONLY)
        );
        $bundled = $this->bundled->getRules();
        $old = self::byId(RuleProvider::resolve([$bundled, $oldRules]));
        $new = self::byId(RuleProvider::resolve([$bundled, $newRules]));
        foreach (array_unique($overridden) as $id) {
            if (($old[$id] ?? null) != ($new[$id] ?? null)) {
                $flagged[] = $id;
            }
        }
        return array_values(array_unique($flagged));
    }

    /**
     * @return array<string, array> rules by id, without the "source" tag
     */
    private static function byId(array $rules): array
    {
        $byId = [];
        foreach ($rules as $rule) {
            unset($rule['source']);
            $byId[(string)$rule['id']] = $rule;
        }
        return $byId;
    }

    private function idList(string $path): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string)$this->scopeConfig->getValue($path)))));
    }

    private static function messages(array $raw): array
    {
        $messages = [];
        foreach ($raw as $message) {
            if (count($messages) === self::MAX_MESSAGES) {
                break;
            }
            if (!is_array($message) || !is_string($message['id'] ?? null) || $message['id'] === ''
                || !is_string($message['text'] ?? null)
            ) {
                continue;
            }
            $messages[] = [
                'id' => $message['id'],
                'level' => in_array($message['level'] ?? null, self::LEVELS, true) ? $message['level'] : 'info',
                'text' => mb_substr($message['text'], 0, self::MAX_TEXT),
                'url' => self::httpsOrNull($message['url'] ?? null),
            ];
        }
        return $messages;
    }

    private static function optionalString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function httpsOrNull(mixed $url): ?string
    {
        return is_string($url) && str_starts_with(strtolower($url), 'https://') && parse_url($url, PHP_URL_HOST)
            ? $url : null;
    }

    private static function uuid4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
