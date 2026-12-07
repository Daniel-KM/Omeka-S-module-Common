<?php declare(strict_types=1);

namespace Common;

/**
 * @var Module $this
 * @var \Laminas\ServiceManager\ServiceLocatorInterface $services
 * @var string $newVersion
 * @var string $oldVersion
 *
 * @var \Doctrine\DBAL\Connection $connection
 * @var \Doctrine\ORM\EntityManager $entityManager
 * @var \Omeka\View\Helper\Url $url
 * @var \Omeka\Api\Manager $api
 * @var \Omeka\Mvc\Controller\Plugin\Messenger $messenger
 */
$plugins = $services->get('ControllerPluginManager');
$helpers = $services->get('ViewHelperManager');
$url = $helpers->get('url');
// Api is not available when upgrading with module AdvancedSearch.
// $api = $plugins->get('api');
// $config = require dirname(__DIR__, 2) . '/config/module.config.php';
// $settings = $services->get('Omeka\Settings');
// $translate = $plugins->get('translate');
$connection = $services->get('Omeka\Connection');
$messenger = $plugins->get('messenger');
// $entityManager = $services->get('Omeka\EntityManager');

$this->preparePsrMessage();
$this->checkExtensionIntl();
$this->fixIndexes();
$this->checkGeneric();
$this->ensureSecretKey();

if (version_compare($oldVersion, '3.4.85', '<')) {
    // initDataToPopulate() now seeds array defaults (multi-checkbox,
    // multi-select) on first init via a per-module per-scope sentinel. To avoid
    // re-seeding array defaults on existing installs (where a missing row may
    // mean "user emptied the field"), pre-seed the sentinel for every (module,
    // scope, target) tuple that already has at least one setting row from that
    // module's defaults.
    /** @var \Omeka\ModuleManager\ModuleManager $moduleManager */
    $moduleManager = $services->get('Omeka\ModuleManager');
    $scopes = [
        'config' => ['table' => 'setting', 'targetCol' => null],
        'site_settings' => ['table' => 'site_setting', 'targetCol' => 'site_id'],
        'user_settings' => ['table' => 'user_setting', 'targetCol' => 'user_id'],
    ];

    $mergedConfig = $services->get('Config');
    foreach ($moduleManager->getModules() as $moduleName => $module) {
        $moduleNs = strtolower((string) $moduleName);
        $config = $mergedConfig;
        if (!isset($config[$moduleNs]) || !is_array($config[$moduleNs])) {
            $moduleFile = $module->getModuleFilePath();
            $configFile = $moduleFile ? dirname($moduleFile) . '/config/module.config.php' : null;
            if (!$configFile || !is_readable($configFile)) {
                continue;
            }
            try {
                $config = @include $configFile;
            } catch (\Throwable $e) {
                continue;
            }
            if (!is_array($config)) {
                continue;
            }
        }

        foreach ($scopes as $scope => $tableSpec) {
            $defaults = $config[$moduleNs][$scope] ?? null;
            if (!is_array($defaults) || !$defaults) {
                continue;
            }
            $sentinelKey = $moduleNs . '_initialized_' . $scope;
            $defaultIds = array_keys($defaults);

            if ($tableSpec['targetCol'] === null) {
                $sql = sprintf('SELECT 1 FROM %s WHERE id IN (?) LIMIT 1', $tableSpec['table']);
                $found = $connection->executeQuery(
                    $sql,
                    [$defaultIds],
                    [\Doctrine\DBAL\Connection::PARAM_STR_ARRAY]
                )->fetchOne();
                if ($found) {
                    $connection->executeStatement(
                        sprintf('INSERT IGNORE INTO %s (id, value) VALUES (?, ?)', $tableSpec['table']),
                        [$sentinelKey, json_encode('1')]
                    );
                }
                continue;
            }

            $sql = sprintf(
                'SELECT DISTINCT %s FROM %s WHERE id IN (?)',
                $tableSpec['targetCol'],
                $tableSpec['table']
            );
            $targets = $connection->executeQuery(
                $sql,
                [$defaultIds],
                [\Doctrine\DBAL\Connection::PARAM_STR_ARRAY]
            )->fetchFirstColumn();

            foreach ($targets as $targetId) {
                $connection->executeStatement(
                    sprintf(
                        'INSERT IGNORE INTO %s (id, %s, value) VALUES (?, ?, ?)',
                        $tableSpec['table'],
                        $tableSpec['targetCol']
                    ),
                    [$sentinelKey, $targetId, json_encode('1')]
                );
            }
        }
    }

    $message = new \Common\Stdlib\PsrMessage(
        'The dialog template and related view helpers have been improved for accessibility (ARIA): proper heading level (h2), aria-labelledby/aria-describedby on the dialog, aria-label on close buttons, role/aria-live on messages. Modules and themes overriding this template or using its CSS classes should be reviewed and updated accordingly.' // @translate
    );
    $messenger->addWarning($message);
}

if (version_compare($oldVersion, '3.4.89', '<')) {
    // Protect the shared sensitive directories with a deny-all .htaccess: the
    // Omeka logs and the sensitive sub-directories of "files/". Idempotent.
    $config = $services->get('Config');
    $basePath = $config['file_store']['local']['base_path'] ?? null ?: (OMEKA_PATH . '/files');
    // The module is not active during its own upgrade, so its config is not
    // merged and its services are not registered: build the directory manager
    // directly.
    $directoryManager = new \Common\Stdlib\DirectoryManager($services->get('Omeka\Logger'));
    $directoryManager->protectDirectory(OMEKA_PATH . '/logs');
    $directoryManager->protectSensitiveDirectories($basePath);
}

if (version_compare($oldVersion, '3.4.96', '<')) {
    // The trusted proxies are managed in the main settings, so merge the lists
    // of the modules into it and remove them.
    $settings = $services->get('Omeka\Settings');
    $moduleKeys = [
        'access_ip_proxy_trusted',
        'analytics_trusted_proxies',
        'analyticssnippet_trusted_proxies',
        'botchallenge_trusted_proxies',
        'lockout_trusted_proxies',
    ];
    $trustedProxies = (array) ($settings->get('trusted_proxies') ?: []);
    $hasModuleKeys = false;
    foreach ($moduleKeys as $moduleKey) {
        $value = $settings->get($moduleKey);
        if ($value === null) {
            continue;
        }
        $hasModuleKeys = true;
        $trustedProxies = array_merge($trustedProxies, is_array($value) ? $value : [(string) $value]);
        $settings->delete($moduleKey);
    }
    if ($hasModuleKeys) {
        $trustedProxies = \Common\Stdlib\ClientIp::normalizeTrustedProxies($trustedProxies);
        $settings->set('trusted_proxies', $trustedProxies);
        if ($trustedProxies) {
            $messenger->addWarning(new \Common\Stdlib\PsrMessage(
                'The trusted reverse proxies are now managed in the security section of the main settings and apply to all modules, including the ones that grant rights or lock out by ip. Check that each one is a reverse proxy of the server: {list}.', // @translate
                ['list' => implode(', ', $trustedProxies)]
            ));
        }
    }
}

if (version_compare($oldVersion, '3.4.97', '<')) {
    // The module Access 3.4.51 stored the exact private address of the proxy,
    // that changes when a container is recreated: trust its private range.
    $settings = $services->get('Omeka\Settings');
    $trustedProxies = (array) ($settings->get('trusted_proxies') ?: []);
    $accessVersion = $connection->fetchOne('SELECT `version` FROM `module` WHERE `id` = "Access"');
    if ($accessVersion
        && version_compare((string) $accessVersion, '3.4.51', '>=')
        && count($trustedProxies) === 1
        && strpos((string) reset($trustedProxies), '/') === false
    ) {
        $proxy = (string) reset($trustedProxies);
        $range = \Common\Stdlib\TrustedProxies::widen($proxy);
        if ($range !== $proxy) {
            $settings->set('trusted_proxies', [$range]);
            $messenger->addWarning(new \Common\Stdlib\PsrMessage(
                'The trusted proxy {ip} has been replaced by its private range {range}, so it remains valid when the proxy changes of address. Revert it in the security section of the main settings if other machines of this network are not trusted.', // @translate
                ['ip' => $proxy, 'range' => $range]
            ));
        }
    }

    \Common\Stdlib\TrustedProxies::autoDetect($services);
}

if (version_compare($oldVersion, '3.4.98', '<')) {
    // The reports of the checks (module Easy Admin) and the outputs of the jobs
    // (module Spreadsheet) are protected too.
    $config = $services->get('Config');
    $basePath = $config['file_store']['local']['base_path'] ?? null ?: (OMEKA_PATH . '/files');
    $directoryManager = new \Common\Stdlib\DirectoryManager($services->get('Omeka\Logger'));
    $directoryManager->protectSensitiveDirectories($basePath);
}
