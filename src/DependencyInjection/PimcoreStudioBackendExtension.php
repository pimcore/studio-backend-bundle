<?php
declare(strict_types=1);

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Bundle\StudioBackendBundle\DependencyInjection;

use Exception;
use InvalidArgumentException;
use Pimcore\Bundle\CoreBundle\DependencyInjection\ConfigurationHelper;
use Pimcore\Bundle\StudioBackendBundle\Asset\Encoder\TextEncoderInterface;
use Pimcore\Bundle\StudioBackendBundle\Asset\Service\DownloadServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Asset\Service\ExecutionEngine\ZipServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Service\CreateServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Service\DocumentTypeServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementDeleteServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\EventSubscriber\CorsSubscriber;
use Pimcore\Bundle\StudioBackendBundle\EventSubscriber\RateLimitSubscriber;
use Pimcore\Bundle\StudioBackendBundle\Exception\InvalidHostException;
use Pimcore\Bundle\StudioBackendBundle\Exception\InvalidUrlPrefixException;
use Pimcore\Bundle\StudioBackendBundle\Export\Service\CsvExportService;
use Pimcore\Bundle\StudioBackendBundle\Export\Service\XlsxExportService;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\Collector\DataObject\FieldDefinitionCollector;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\ConfigurationServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Mcp\McpPath;
use Pimcore\Bundle\StudioBackendBundle\Mcp\McpServerResourceProvider;
use Pimcore\Bundle\StudioBackendBundle\Mcp\ProtectedResourceProvider;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Repository\McpServerConfigRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Mercure\Service\UrlServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Metadata\Service\DataAdapterServiceInterface as MetadataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Note\Service\NoteServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Notification\Dispatch\Channel\EmailChannel;
use Pimcore\Bundle\StudioBackendBundle\Notification\Dispatch\Channel\Messenger\SendNotificationEmailHandler;
use Pimcore\Bundle\StudioBackendBundle\OAuth\Client\CimdClientMetadataResolver;
use Pimcore\Bundle\StudioBackendBundle\OAuth\Contract\ResourceRegistryInterface;
use Pimcore\Bundle\StudioBackendBundle\OAuth\Contract\TokenValidatorInterface;
use Pimcore\Bundle\StudioBackendBundle\OAuth\Controller\AuthorizationServerMetadataController;
use Pimcore\Bundle\StudioBackendBundle\OAuth\Controller\AuthorizeController;
use Pimcore\Bundle\StudioBackendBundle\OAuth\Controller\ClientRegistrationController;
use Pimcore\Bundle\StudioBackendBundle\OAuth\EventSubscriber\OAuthCorsSubscriber;
use Pimcore\Bundle\StudioBackendBundle\OAuth\EventSubscriber\OAuthEndpointGuardSubscriber;
use Pimcore\Bundle\StudioBackendBundle\OAuth\Resolver\RequestResourceResolver;
use Pimcore\Bundle\StudioBackendBundle\OAuth\Server\AuthorizationServerFactory;
use Pimcore\Bundle\StudioBackendBundle\OAuth\Server\PendingAuthorizationStore;
use Pimcore\Bundle\StudioBackendBundle\OAuth\Server\Repository\AccessTokenRepository;
use Pimcore\Bundle\StudioBackendBundle\OAuth\Server\Repository\ClientRepository;
use Pimcore\Bundle\StudioBackendBundle\OAuth\Service\AuthorizationConsentServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Service\OpenApiServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Perspective\Repository\ElementTreeWidgetConfigRepository;
use Pimcore\Bundle\StudioBackendBundle\Perspective\Repository\PerspectiveConfigRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Perspective\Service\WidgetServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Perspective\Service\WidgetValidationServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Authenticator\Mcp\OAuthAccessTokenAuthenticator;
use Pimcore\Bundle\StudioBackendBundle\Security\Authenticator\Mcp\PatAuthenticator;
use Pimcore\Bundle\StudioBackendBundle\Security\EntryPoint\McpAuthenticationEntryPoint;
use Pimcore\Bundle\StudioBackendBundle\Security\TwoFactor\UserCondition;
use Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Repository\SettingRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Repository\SettingsStoreCopyProvider;
use Pimcore\Bundle\StudioBackendBundle\Translation\Service\AdminLanguageServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Twig\Initializers\SandboxExtensionInitializerInterface;
use Pimcore\Bundle\StudioBackendBundle\User\Service\KeyBindingServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\User\Service\MailServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\User\Service\UserLoginServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Config\ConfigKeyMapper;
use Pimcore\Config\SettingsStoreCopy\ConfigProviderInterface;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use function interface_exists;
use function sprintf;

/**
 * This is the class that loads and manages your bundle configuration.
 *
 * @link http://symfony.com/doc/current/cookbook/bundles/extension.html
 */

/**
 * @internal
 */
class PimcoreStudioBackendExtension extends Extension implements PrependExtensionInterface
{
    private const string FIREWALL_PATTERN = '^{prefix}(/.*)?$';

    private const string MCP_FIREWALL_PATTERN = McpPath::FIREWALL_PATTERN;

    private const string ARG_ISSUER = '$issuer';

    private const string ARG_ENABLED = '$enabled';

    /**
     * {@inheritdoc}
     *
     * @throws Exception
     */
    public function load(array $configs, ContainerBuilder $container): void
    {
        // Load services and configuration
        $loader = new YamlFileLoader($container, new FileLocator(__DIR__ . '/../../config'));

        $files = glob(__DIR__ . '/../../config/*.yaml');
        foreach ($files as $file) {
            $loader->load(
                basename($file)
            );
        }

        $configuration = new Configuration();
        $config = $this->processConfiguration($configuration, $configs);

        $this->checkValidUrlPrefix($config['url_prefix']);
        $this->checkValidServers($config['open_api_servers']);

        $definition = $container->getDefinition(OpenApiServiceInterface::class);
        $definition->setArguments([
            '$routePrefix' => $config['url_prefix'],
            '$openApiScanPaths' => $config['open_api_scan_paths'],
            '$openApiServers' => $config['open_api_servers'],
        ]);

        $definition = $container->getDefinition(CorsSubscriber::class);
        $definition->setArgument('$allowedHosts', $config['allowed_hosts_for_cors']);

        $definition = $container->getDefinition(RateLimitSubscriber::class);
        $definition->setArgument(self::ARG_ENABLED, $config['rate_limiting']['enabled']);

        $definition = $container->getDefinition(DownloadServiceInterface::class);
        $definition->setArgument('$defaultFormats', $config['asset_default_formats']);

        $definition = $container->getDefinition(ElementDeleteServiceInterface::class);
        $definition->setArgument('$recycleBinThreshold', $config['element_recycle_bin_threshold']);

        $definition = $container->getDefinition(ZipServiceInterface::class);
        $definition->setArgument('$downloadLimits', $config['asset_download_settings']);

        $definition = $container->getDefinition(TextEncoderInterface::class);
        $definition->setArgument('$maxFileSize', $config['asset_text_settings']['max_file_size']);

        $definition = $container->getDefinition(CsvExportService::class);
        $definition->setArgument('$defaultDelimiter', $config['csv_settings']['default_delimiter']);

        $definition = $container->getDefinition(CreateServiceInterface::class);
        $definition->setArgument('$defaultControllers', $config['documents']['default_controllers']);

        $definition = $container->getDefinition(XlsxExportService::class);
        $definition->setArgument('$defaultDelimiter', $config['csv_settings']['default_delimiter']);

        $definition = $container->getDefinition(ConfigurationServiceInterface::class);
        $definition->setArgument('$assetPredefinedColumns', $config['grid']['asset']['predefined_columns']);

        $definition = $container->getDefinition(ConfigurationServiceInterface::class);

        $definition->setArgument(
            '$assetSearchPredefinedColumns',
            $config['search_grid']['asset']['predefined_columns']
        );

        $definition->setArgument(
            '$dataObjectSearchPredefinedColumns',
            $config['search_grid']['data_object']['predefined_columns']
        );

        $definition = $container->getDefinition(FieldDefinitionCollector::class);
        $definition->setArgument('$skipFieldTypes', $config['grid']['data_object']['skip_field_types']);

        $definition = $container->getDefinition(ConfigurationServiceInterface::class);
        $definition->setArgument('$dataObjectPredefinedColumns', $config['grid']['data_object']['predefined_columns']);

        $definition = $container->getDefinition(NoteServiceInterface::class);
        $definition->setArgument('$noteTypes', $config['notes']['types']);

        $definition = $container->getDefinition(MetadataAdapterServiceInterface::class);
        $definition->setArgument('$studioAdapters', $config['asset_metadata_adapter_mapping']);

        $definition = $container->getDefinition(DataAdapterServiceInterface::class);
        $definition->setArgument('$dataAdapters', $config['data_object_data_adapter_mapping']);

        $definition = $container->getDefinition(DocumentTypeServiceInterface::class);
        $definition->setArgument('$typeAdapters', $config['document_type_adapter_mapping']);

        $definition = $container->getDefinition(KeyBindingServiceInterface::class);
        $definition->setArgument('$defaultKeyBindings', $config['user']['default_key_bindings']);

        $definition = $container->getDefinition(MailServiceInterface::class);
        $definition->setArgument('$fromEmail', $config['studio_from_default_email']);

        $definition = $container->getDefinition(SendNotificationEmailHandler::class);
        $definition->setArgument('$fromEmail', $config['studio_from_default_email']);
        $definition->setArgument('$template', $config['notifications']['email']['template']);

        // Studio UI base path for the email deep links and the login token links; default it
        // since studio-ui isn't a hard dependency.
        if (!$container->hasParameter('pimcore_studio_ui.url_path')) {
            $container->setParameter('pimcore_studio_ui.url_path', '/pimcore-studio');
        }
        $container->getDefinition(EmailChannel::class)
            ->setArgument('$studioPath', '%pimcore_studio_ui.url_path%');
        $container->getDefinition(UserLoginServiceInterface::class)
            ->setArgument('$studioPath', '%pimcore_studio_ui.url_path%');

        $definition = $container->getDefinition(WidgetServiceInterface::class);
        $definition->setArgument('$widgetTypes', $config['widget_types']);

        $definition = $container->getDefinition(WidgetValidationServiceInterface::class);
        $definition->setArgument('$widgetTypes', $config['widget_types']);

        $defaultPerspective = ConfigKeyMapper::convertKeysForApp(
            $this->getParsedConfig(
                __DIR__ . '/../../config/pimcore/default_perspective.yaml'
            )
        );

        $definition = $container->getDefinition(ElementTreeWidgetConfigRepository::class);
        $definition->setArguments([
            '$defaultPerspective' => $defaultPerspective,
            '$widgetConfigurations' => $config[Configuration::TREE_WIDGETS_NODE],
            '$storageConfig' => $config['config_location'][Configuration::TREE_WIDGETS_NODE],
        ]);

        $definition = $container->getDefinition(PerspectiveConfigRepositoryInterface::class);
        $definition->setArguments([
            '$defaultPerspective' => $defaultPerspective,
            '$perspectiveConfigurations' => $config[Configuration::PERSPECTIVES_NODE],
            '$storageConfig' => $config['config_location'][Configuration::PERSPECTIVES_NODE],
        ]);

        $definition = $container->getDefinition(UrlServiceInterface::class);
        $definition->setArguments([
            '$serverSideUrl' => $config['mercure_settings']['hub_url_server'],
            '$clientSideUrl' => $config['mercure_settings']['hub_url_client'],
            '$resourceIdentifier' => $config['mercure_settings']['resource_identifier'],
        ]);

        $container->setParameter(
            'pimcore_studio_backend.gdpr_data_extractor',
            $config['gdpr_data_extractor']
        );

        $container->setParameter(
            'pimcore_studio_backend.notifications.channels',
            $config['notifications']['channels']
        );

        // Embedded OAuth authorization server. Expose the config as parameters
        // (route/authenticator activation gates on `oauth.enabled`) and seed the
        // resource registry. Kept isolated: only parameters and the module's own
        // services, no changes to the global security configuration.
        $container->setParameter('pimcore_studio_backend.oauth.enabled', $config['oauth']['enabled']);
        $container->setParameter('pimcore_studio_backend.oauth.issuer', $config['oauth']['issuer']);
        $container->setParameter('pimcore_studio_backend.oauth.keys', $config['oauth']['keys']);
        $container->setParameter('pimcore_studio_backend.oauth.clients', $config['oauth']['clients']);
        $container->setParameter('pimcore_studio_backend.oauth.resources', $config['oauth']['resources']);

        $container->getDefinition(ResourceRegistryInterface::class)
            ->setArgument('$resources', $config['oauth']['resources']);

        $container->getDefinition(TokenValidatorInterface::class)
            ->setArgument('$publicKey', $config['oauth']['keys']['public_key'])
            ->setArgument(self::ARG_ISSUER, $config['oauth']['issuer']);

        $container->getDefinition(OAuthAccessTokenAuthenticator::class)
            ->setArgument(self::ARG_ENABLED, $config['oauth']['enabled'])
            ->setArgument(self::ARG_ISSUER, $config['oauth']['issuer']);

        $container->getDefinition(RequestResourceResolver::class)
            ->setArgument(self::ARG_ISSUER, $config['oauth']['issuer']);

        $container->getDefinition(McpAuthenticationEntryPoint::class)
            ->setArgument('$oauthEnabled', $config['oauth']['enabled']);

        $container->getDefinition(OAuthCorsSubscriber::class)
            ->setArgument(self::ARG_ENABLED, $config['oauth']['enabled'])
            ->setArgument('$allowedOrigins', $config['oauth']['cors_allowed_origins']);

        // Master switch for the endpoints themselves: the OAuth routes are declared
        // unconditionally, so without this they stay reachable (and erroring) while
        // the server is off.
        $container->getDefinition(OAuthEndpointGuardSubscriber::class)
            ->setArgument(self::ARG_ENABLED, $config['oauth']['enabled']);

        // The bundle's own MCP endpoints as a protected resource, so an installation that
        // enables OAuth does not have to hand-write the entry to get a working server. The
        // service lives in the MCP module and reads OAuth configuration, which is the correct
        // direction: MCP is a consumer of the authorization server, not part of it.
        $container->getDefinition(ProtectedResourceProvider::class)
            ->setArgument(self::ARG_ENABLED, $config['oauth']['enabled'])
            ->setArgument(self::ARG_ISSUER, $config['oauth']['issuer']);

        // Same for the MCP servers managed through Studio, one resource each.
        $container->getDefinition(McpServerResourceProvider::class)
            ->setArgument(self::ARG_ENABLED, $config['oauth']['enabled'])
            ->setArgument(self::ARG_ISSUER, $config['oauth']['issuer']);

        // Authorization server (token issuance).
        $container->getDefinition(ClientRepository::class)
            ->setArgument('$clients', $config['oauth']['clients']);

        $container->getDefinition(AccessTokenRepository::class)
            ->setArgument(self::ARG_ISSUER, $config['oauth']['issuer']);

        // Both flags, like registration below: the sub-flag qualifies a server that runs.
        $clientCredentials = $config['oauth']['client_credentials'];
        $clientCredentialsEnabled = $clientCredentials['enabled'] && $config['oauth']['enabled'];

        $container->getDefinition(AuthorizationServerFactory::class)
            ->setArgument('$privateKey', $config['oauth']['keys']['private_key'])
            ->setArgument('$passphrase', $config['oauth']['keys']['passphrase'])
            ->setArgument('$encryptionKey', $config['oauth']['keys']['encryption_key'])
            ->setArgument('$accessTokenTtl', $config['oauth']['access_token_ttl'])
            ->setArgument('$authCodeTtl', $config['oauth']['auth_code_ttl'])
            ->setArgument('$refreshTokenTtl', $config['oauth']['refresh_token_ttl'])
            ->setArgument('$allowLocalhostLoopback', $config['oauth']['allow_localhost_loopback_redirect'])
            ->setArgument('$clientCredentialsEnabled', $clientCredentialsEnabled)
            ->setArgument('$clientCredentialsAccessTokenTtl', $clientCredentials['access_token_ttl']);

        // What the service-user schema reports: the grant only works when the server runs as well.
        $container->setParameter('pimcore_studio_backend.oauth.client_credentials_enabled', $clientCredentialsEnabled);

        $cimd = $config['oauth']['client_id_metadata_documents'];
        $container->setParameter('pimcore_studio_backend.oauth.cimd_enabled', $cimd['enabled']);

        $dcrEnabled = $config['oauth']['dynamic_client_registration']['enabled'];
        $container->setParameter('pimcore_studio_backend.oauth.dcr_enabled', $dcrEnabled);

        $container->getDefinition(AuthorizationServerMetadataController::class)
            ->setArgument(self::ARG_ISSUER, $config['oauth']['issuer'])
            ->setArgument('$clientIdMetadataDocumentSupported', $cimd['enabled'])
            ->setArgument('$registrationEnabled', $dcrEnabled)
            ->setArgument('$clientCredentialsEnabled', $clientCredentialsEnabled);

        $container->getDefinition(CimdClientMetadataResolver::class)
            ->setArgument(self::ARG_ENABLED, $cimd['enabled'])
            ->setArgument('$allowedHosts', $cimd['allowed_hosts'])
            ->setArgument('$allowInsecure', $cimd['allow_insecure'])
            ->setArgument('$cacheTtl', $cimd['cache_ttl']);

        // Both flags, not just the sub-flag: registration writes a row from an open,
        // unauthenticated endpoint, so it must not depend on OAuthEndpointGuardSubscriber
        // being the only thing that refuses it. An install carrying a stale
        // dynamic_client_registration flag while OAuth is off then has the controller
        // itself answer 404, which is also the honest reading of the sub-flag: it
        // qualifies a feature that is not running.
        $container->getDefinition(ClientRegistrationController::class)
            ->setArgument(self::ARG_ENABLED, $dcrEnabled && $config['oauth']['enabled']);

        $container->getDefinition(AuthorizeController::class)
            ->setArgument('$consentPath', $config['oauth']['consent_path']);

        $container->getDefinition(PendingAuthorizationStore::class)
            ->setArgument('$ttl', $config['oauth']['auth_code_ttl']);

        $container->getDefinition(AuthorizationConsentServiceInterface::class)
            ->setArgument(self::ARG_ISSUER, $config['oauth']['issuer']);

        $definition = $container->getDefinition(SettingRepositoryInterface::class);
        $definition->setArguments([
            '$adminConfig' => [
                Configuration::ADMIN_SETTINGS_NODE => $config[Configuration::ADMIN_SETTINGS_NODE],
            ],
            '$storageConfig' => $config['config_location'][Configuration::ADMIN_SETTINGS_NODE],
            '$locationAwareConfigRepository' => null,
        ]);

        $this->configureSettingsStoreCopyProvider($config, $container);

        $container->getDefinition(McpServerConfigRepositoryInterface::class)
            ->setArgument('$serverConfigurations', $config[Configuration::MCP_SERVERS_NODE])
            ->setArgument('$storageConfig', $config['config_location'][Configuration::MCP_SERVERS_NODE]);

        $this->populateTwigSandboxExtension($config, $container);

        // MCP authentication token map
        $mcpTokenMap = $config['mcp']['authentication']['tokens'] ?? [];
        $container->setParameter('pimcore_studio_backend.mcp.token_map', $mcpTokenMap);

        $definition = $container->getDefinition(PatAuthenticator::class);
        $definition->setArgument('$tokenMap', $mcpTokenMap);

        $definition = $container->getDefinition(AdminLanguageServiceInterface::class);
        $definition->setArgument('$translationsPath', $config['translations']['path']);
        $definition->setArgument('$defaultTranslationsPath', '%translator.default_path%');

        $container->setParameter(
            'pimcore_studio_backend.translations.auto_create_missing_keys',
            $config['translations']['auto_create_missing_keys']
        );
    }

    /**
     * @throws Exception
     */
    public function prepend(ContainerBuilder $container): void
    {
        if ($container->hasExtension('framework')) {
            // Dedicated shared cache pool for pending OAuth authorizations, so the
            // authorize request and the later consent approval (possibly different
            // workers) hit the same store regardless of the project's cache.app
            // adapter (a per-process adapter such as APCu would lose the request).
            $container->prependExtensionConfig('framework', [
                'cache' => [
                    'pools' => [
                        'pimcore_studio_backend.oauth.pending_authorization' => [
                            'adapter' => 'cache.adapter.filesystem',
                        ],
                        // Cache for fetched Client ID Metadata Documents (CIMD).
                        'pimcore_studio_backend.oauth.client_metadata' => [
                            'adapter' => 'cache.adapter.filesystem',
                        ],
                        // MCP session store (per-server, keyed by slug); dedicated so
                        // it never collides with another bundle's MCP sessions.
                        'pimcore_studio_backend.mcp.session' => [
                            'adapter' => 'cache.adapter.filesystem',
                        ],
                    ],
                ],
            ]);
        }

        // Load bundles
        $loader = new YamlFileLoader($container, new FileLocator(__DIR__ . '/../../config/prepend'));
        if ($container->hasExtension('pimcore_application_logger')) {
            $loader->load('bundle_application_logger.yaml');
        }
        if ($container->hasExtension('pimcore_custom_reports')) {
            $loader->load('bundle_custom_reports.yaml');
        }
        if ($container->hasExtension('pimcore_seo')) {
            $loader->load('bundle_seo.yaml');
        }
        $loader->load('rate_limiter.yaml');
        // Routes the email channel's send message onto the pimcore_core transport (see the file).
        $loader->load('notification.yaml');
        // Routes the classification store's search index remap onto it as well (see the file).
        $loader->load('classification_store.yaml');

        $containerConfig = ConfigurationHelper::getConfigNodeFromSymfonyTree(
            $container,
            Configuration::ROOT_NODE
        );

        $urlPrefix = rtrim($containerConfig['url_prefix'], '/');

        if (!$container->hasParameter('pimcore_studio_backend.firewall_settings')) {
            $containerConfig['security_firewall']['pattern'] = str_replace(
                '{prefix}',
                $urlPrefix,
                self::FIREWALL_PATTERN
            );
            $container->setParameter('pimcore_studio_backend.firewall_settings', $containerConfig['security_firewall']);
        }

        $container->setParameter('pimcore_studio_backend.url_prefix', $urlPrefix);

        // Default MCP token map (overwritten in load() with actual config)
        if (!$container->hasParameter('pimcore_studio_backend.mcp.token_map')) {
            $container->setParameter('pimcore_studio_backend.mcp.token_map', []);
        }

        // MCP firewall settings (separate firewall for /pimcore-mcp/ routes)
        if (!$container->hasParameter('pimcore_studio_backend.mcp_firewall_settings')) {
            $container->setParameter('pimcore_studio_backend.mcp_firewall_settings', [
                'pattern' => self::MCP_FIREWALL_PATTERN,
                'user_checker' => 'Pimcore\Security\User\UserChecker',
                'provider' => 'pimcore_studio_backend',
                'stateless' => true,
                // Throttles guesses at MCP bearer credentials. PatAuthenticator builds its
                // UserBadge before performing any lookup, so LoginThrottlingListener
                // (CheckPassportEvent, priority 2080) can reject a throttled client before
                // any database work happens.
                //
                // A limiter service is supplied deliberately: without it Symfony builds a
                // DefaultLoginRateLimiter whose derived per-IP tier is peeked by every
                // client on an address, so guesses against one credential can push an
                // unrelated valid credential into a 429. McpLoginRateLimiter has a single
                // tier and exempts anything that resolves to a user. max_attempts and
                // interval are ignored when limiter is set - tune limiter.studio_mcp_login
                // via framework.rate_limiter instead.
                'login_throttling' => [
                    'limiter' => 'Pimcore\Bundle\StudioBackendBundle\Security\RateLimiter\McpLoginRateLimiterInterface',
                ],
                'entry_point' =>
                    'Pimcore\Bundle\StudioBackendBundle\Security\EntryPoint\McpAuthenticationEntryPoint',
                'custom_authenticators' => [
                    'Pimcore\Bundle\StudioBackendBundle\Security\Authenticator\Mcp\SessionBridgeAuthenticator',
                    'Pimcore\Bundle\StudioBackendBundle\Security\Authenticator\Mcp\McpAccessTokenAuthenticator',
                    // Must precede PatAuthenticator: it claims JWT-shaped bearers and
                    // yields (returns null on failure) to Pat for opaque tokens.
                    'Pimcore\Bundle\StudioBackendBundle\Security\Authenticator\Mcp\OAuthAccessTokenAuthenticator',
                    'Pimcore\Bundle\StudioBackendBundle\Security\Authenticator\Mcp\PatAuthenticator',
                ],
            ]);
        }

        $processedConfig = $this->processConfiguration(
            new Configuration(),
            $container->getExtensionConfig(Configuration::ROOT_NODE)
        );

        foreach ($processedConfig['mercure_settings'] as $key => $setting) {
            if ($container->hasParameter('pimcore_studio_backend.mercure_settings.' . $key)) {
                continue;
            }

            $container->setParameter(
                'pimcore_studio_backend.mercure_settings.' . $key,
                $processedConfig['mercure_settings'][$key]
            );
        }

        $this->prependTwoFactorConfig($container, $processedConfig[Configuration::TWO_FACTOR_AUTHENTICATION_NODE]);

        $this->prependCustomConfig($container, $containerConfig, Configuration::PERSPECTIVES_NODE);
        $this->prependCustomConfig($container, $containerConfig, Configuration::TREE_WIDGETS_NODE);
        $this->prependCustomConfig($container, $containerConfig, Configuration::ADMIN_SETTINGS_NODE);
        $this->prependCustomConfig($container, $containerConfig, Configuration::MCP_SERVERS_NODE);
    }

    /**
     * Prepended, so the application's own scheb_two_factor config still wins. `security_tokens`
     * is left to scheb's defaults: lists are merged, so a prepended one could never be narrowed.
     * Without a `server_name`, none is prepended, so core's main-domain default (or no host) applies.
     *
     * @param array{issuer: string, server_name: ?string} $config
     */
    private function prependTwoFactorConfig(ContainerBuilder $container, array $config): void
    {
        if (!$container->hasExtension('scheb_two_factor')) {
            return;
        }

        $google = [
            'enabled' => true,
            'issuer' => $config['issuer'],
        ];
        if ($config['server_name'] !== null) {
            $google['server_name'] = $config['server_name'];
        }

        $container->prependExtensionConfig('scheb_two_factor', [
            'two_factor_condition' => UserCondition::class,
            'google' => $google,
        ]);
    }

    /**
     * @throws InvalidHostException
     */
    private function checkValidServers(array $servers): void
    {
        if (empty($servers)) {
            return;
        }

        foreach ($servers as $serverUrl) {
            if (!filter_var($serverUrl['url'], FILTER_VALIDATE_URL)) {
                throw new InvalidHostException(
                    sprintf('The server URL "%s" is not a valid URL.', $serverUrl)
                );
            }
        }
    }

    /**
     * @throws InvalidUrlPrefixException
     */
    private function checkValidUrlPrefix(string $urlPrefix): void
    {
        if (!str_starts_with($urlPrefix, '/')) {
            throw new InvalidUrlPrefixException(
                sprintf('The URL prefix "%s" must start with a slash.', $urlPrefix)
            );
        }

        // Check if the prefix contains only valid URL path characters
        if (!preg_match('/^\/[a-zA-Z0-9\-_\/]*$/', $urlPrefix)) {
            throw new InvalidUrlPrefixException(
                sprintf('The URL prefix "%s" must only contain valid URL characters.', $urlPrefix)
            );
        }
    }

    /**
     * @throws Exception
     */
    private function prependCustomConfig(ContainerBuilder $container, array $containerConfig, string $node): void
    {
        $configLocation = $containerConfig['config_location'][$node];
        $configDir = $configLocation['write_target']['options']['directory'];

        // Track the directory, not only the files loaded from it: a configuration saved at
        // runtime is a new file there, and the container has to rebuild for it. Without this
        // it only did when Pimcore could touch config/services.yaml, which it skips whenever
        // PHP-FPM cannot write that file. Core imports its own config directories the same
        // way (Kernel::registerContainerConfiguration()); this also covers the directory not
        // existing until the first configuration is saved.
        $container->fileExists($configDir, '/\.ya?ml$/');

        $configLoader = new YamlFileLoader(
            $container,
            new FileLocator($configDir)
        );

        $configs = ConfigurationHelper::getSymfonyConfigFiles($configDir);
        foreach ($configs as $config) {
            $configLoader->load($config);
        }
    }

    /**
     * The command that copies settings into the settings store (pimcore:config:copy-to-settings-store)
     * is not part of every supported pimcore/pimcore version. Without it, the admin settings are simply
     * not offered to it.
     */
    private function configureSettingsStoreCopyProvider(array $config, ContainerBuilder $container): void
    {
        if (!interface_exists(ConfigProviderInterface::class)) {
            $container->removeDefinition(SettingsStoreCopyProvider::class);

            return;
        }

        $container->getDefinition(SettingsStoreCopyProvider::class)
            ->setArgument('$adminSettings', $config[Configuration::ADMIN_SETTINGS_NODE]);
    }

    private function populateTwigSandboxExtension(array $config, ContainerBuilder $container): void
    {
        $definition = $container->getDefinition(SandboxExtensionInitializerInterface::class);

        $definition->setArgument(
            '$allowedTags',
            $config['twig']['sandbox_security_policy']['tags']
        );
        $definition->setArgument(
            '$allowedFilters',
            $config['twig']['sandbox_security_policy']['filters']
        );
        $definition->setArgument(
            '$allowedFunctions',
            $config['twig']['sandbox_security_policy']['functions']
        );

        // Core's sandbox lists. The default initializer denies all object access and only applies
        // $blockedFunctions; the class and method lists are passed for custom initializers and BC.
        $definition->setArgument(
            '$blockedClasses',
            '%pimcore.templating.twig.sandbox_security_policy.blocked_classes%'
        );
        $definition->setArgument(
            '$allowedClasses',
            '%pimcore.templating.twig.sandbox_security_policy.allowed_classes%'
        );
        $definition->setArgument(
            '$blockedFunctions',
            '%pimcore.templating.twig.sandbox_security_policy.blocked_functions%'
        );
        $definition->setArgument(
            '$hardBlockedMethods',
            '%pimcore.templating.twig.sandbox_security_policy.hard_blocked_methods%'
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    private function getParsedConfig(string $fileLocation): array
    {
        try {
            return Yaml::parseFile($fileLocation);
        } catch (ParseException $e) {
            throw new InvalidArgumentException(
                sprintf('The file "%s" does not contain valid YAML.', $fileLocation),
                0,
                $e
            );
        }
    }
}
