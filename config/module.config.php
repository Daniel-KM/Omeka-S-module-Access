<?php declare(strict_types=1);

namespace Access;

return [
    'service_manager' => [
        'factories' => [
            Stdlib\AccessCascade::class => Service\Stdlib\AccessCascadeFactory::class,
            'Access\SpamChecker' => Service\SpamCheckerFactory::class,
        ],
        // The local store is protected by the rules of Apache.
        'delegators' => [
            'AmazonS3\File\Store\AwsS3' => [Service\File\Store\RemoteStoreDelegatorFactory::class],
            'AmazonS3Storage\File\Store\AmazonS3Storage' => [Service\File\Store\RemoteStoreDelegatorFactory::class],
            'AnyCloud\File\Store\Aws' => [Service\File\Store\RemoteStoreDelegatorFactory::class],
            'AnyCloud\File\Store\Azure' => [Service\File\Store\RemoteStoreDelegatorFactory::class],
            'AnyCloud\File\Store\DigitalOcean' => [Service\File\Store\RemoteStoreDelegatorFactory::class],
            'AnyCloud\File\Store\Dropbox' => [Service\File\Store\RemoteStoreDelegatorFactory::class],
            'AnyCloud\File\Store\Google' => [Service\File\Store\RemoteStoreDelegatorFactory::class],
            'AnyCloud\File\Store\Scaleway' => [Service\File\Store\RemoteStoreDelegatorFactory::class],
            'AnyCloud\File\Store\Wasabi' => [Service\File\Store\RemoteStoreDelegatorFactory::class],
            'S3FileStore\S3FileStore' => [Service\File\Store\RemoteStoreDelegatorFactory::class],
        ],
    ],
    'api_adapters' => [
        'invokables' => [
            'access_requests' => Api\Adapter\AccessRequestAdapter::class,
        ],
    ],
    'entity_manager' => [
        'mapping_classes_paths' => [
            dirname(__DIR__) . '/src/Entity',
        ],
        'proxy_paths' => [
            dirname(__DIR__) . '/data/doctrine-proxies',
        ],
        /* TODO To be reused when records will be protected. Use another filter or a delegator instead of overriding default one, so it will remain compatible with other modules (group).
        'filters' => [
            // Override Omeka core resource visibility with a new condition.
            'resource_visibility' => Db\Filter\AccessVisibilityFilter::class,
        ],
        */
    ],
    'view_manager' => [
        'template_path_stack' => [
            dirname(__DIR__) . '/view',
        ],
        'strategies' => [
            'ViewJsonStrategy',
        ],
    ],
    'view_helpers' => [
        'invokables' => [
            'accessContactAuthor' => View\Helper\AccessContactAuthor::class,
        ],
        'factories' => [
            'accessLevel' => Service\ViewHelper\AccessLevelFactory::class,
            'formScopeRules' => Service\ViewHelper\FormScopeRulesFactory::class,
            'accessibleMedia' => Service\ViewHelper\AccessibleMediaFactory::class,
            'accessRequest' => Service\ViewHelper\AccessRequestFactory::class,
            'accessStatus' => Service\ViewHelper\AccessStatusFactory::class,
            'isAccessRequestable' => Service\ViewHelper\IsAccessRequestableFactory::class,
            'isAllowedMediaContent' => Service\ViewHelper\IsAllowedMediaContentFactory::class,
            'isUnderEmbargo' => Service\ViewHelper\IsUnderEmbargoFactory::class,
        ],
    ],
    'block_layouts' => [
        'invokables' => [
            'accessRequest' => Site\BlockLayout\AccessRequest::class,
        ],
    ],
    'resource_page_block_layouts' => [
        'invokables' => [
            'accessRequest' => Site\ResourcePageBlockLayout\AccessRequest::class,
            'accessRequestText' => Site\ResourcePageBlockLayout\AccessRequestText::class,
            'accessStatus' => Site\ResourcePageBlockLayout\AccessStatus::class,
        ],
    ],
    'form_elements' => [
        'invokables' => [
            Form\Admin\AccessIpRuleFieldset::class => Form\Admin\AccessIpRuleFieldset::class,
            Form\Admin\AccessRequestFieldset::class => Form\Admin\AccessRequestFieldset::class,
            Form\Admin\AccessSsoIdpRuleFieldset::class => Form\Admin\AccessSsoIdpRuleFieldset::class,
            Form\Admin\QuickSearchAccessLogForm::class => Form\Admin\QuickSearchAccessLogForm::class,
            Form\Admin\QuickSearchAccessRequestForm::class => Form\Admin\QuickSearchAccessRequestForm::class,
            Form\SendMessageForm::class => Form\SendMessageForm::class,
            Form\SettingsFieldset::class => Form\SettingsFieldset::class,
        ],
        // TODO In Omeka, forms with options should be passed as factory to avoid a warning for now.
        'factories' => [
            Form\Admin\AccessRequestForm::class => \Omeka\Form\Factory\InvokableFactory::class,
            Form\Admin\BatchEditFieldset::class => \Omeka\Form\Factory\InvokableFactory::class,
            Form\ConfigForm::class => Service\Form\ConfigFormFactory::class,
            Form\Site\AccessRequestForm::class => \Omeka\Form\Factory\InvokableFactory::class,
        ],
    ],
    'controllers' => [
        'invokables' => [
            Controller\Site\GuestBoardController::class => Controller\Site\GuestBoardController::class,
        ],
        'factories' => [
            Controller\Site\RequestController::class => Service\Controller\SiteRequestControllerFactory::class,
            Controller\AccessFileController::class => Service\Controller\AccessFileControllerFactory::class,
            Controller\AuthorizeController::class => Service\Controller\AuthorizeControllerFactory::class,
            Controller\Admin\LogController::class => Service\Controller\LogControllerFactory::class,
            Controller\Admin\RequestController::class => Service\Controller\RequestControllerFactory::class,
        ],
    ],
    'controller_plugins' => [
        'factories' => [
            'accessLevel' => Service\ControllerPlugin\AccessLevelFactory::class,
            'accessStatus' => Service\ControllerPlugin\AccessStatusFactory::class,
            'isAllowedMediaContent' => Service\ControllerPlugin\IsAllowedMediaContentFactory::class,
            'isExternalUser' => Service\ControllerPlugin\IsExternalUserFactory::class,
            'isUnderEmbargo' => Service\ControllerPlugin\IsUnderEmbargoFactory::class,
        ],
    ],
    'router' => [
        'routes' => [
            'access-authorize' => [
                'type' => \Laminas\Router\Http\Literal::class,
                'options' => [
                    'route' => '/access/authorize',
                    'defaults' => [
                        '__NAMESPACE__' => 'Access\Controller',
                        'controller' => Controller\AuthorizeController::class,
                        'action' => 'authorize',
                    ],
                ],
            ],
            'access-file' => [
                'type' => \Laminas\Router\Http\Segment::class,
                'options' => [
                    // See module Statistics too.
                    // Should manage module Derivative Media too.
                    // Manage module Archive repertory, that can use real names and subdirectories.
                    // For any filename, either use `:filename{?}`, or add a constraint `'filename' => '.+'`.
                    //
                    // Note: [/access] is an optional segment of the route: Apache may not pass the
                    // rewritten url (with prefix /access), but the original one, so the route
                    // matches the url with or without /access.
                    'route' => '[/access]/files/:type/:filename{?}',
                    'constraints' => [
                        'type' => '[^/]+',
                        'filename' => '.+',
                    ],
                    'defaults' => [
                        '__NAMESPACE__' => 'Access\Controller',
                        'controller' => Controller\AccessFileController::class,
                        'action' => 'file',
                    ],
                ],
            ],
            'site' => [
                'child_routes' => [
                    'access-request' => [
                        'type' => \Laminas\Router\Http\Literal::class,
                        'options' => [
                            'route' => '/access-request',
                            'defaults' => [
                                '__NAMESPACE__' => 'Access\Controller\Site',
                                'controller' => Controller\Site\RequestController::class,
                                'action' => 'browse',
                            ],
                        ],
                        'may_terminate' => true,
                        'child_routes' => [
                            'default' => [
                                'type' => \Laminas\Router\Http\Segment::class,
                                'options' => [
                                    'route' => '/:action',
                                    'constraints' => [
                                        'action' => 'browse|submit',
                                    ],
                                    'defaults' => [
                                        'action' => 'browse',
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'guest' => [
                        // The default values for the guest user route are kept
                        // to avoid issues for visitors when an upgrade of
                        // module Guest occurs or when it is disabled.
                        'type' => \Laminas\Router\Http\Literal::class,
                        'options' => [
                            'route' => '/guest',
                        ],
                        'may_terminate' => true,
                        'child_routes' => [
                            'access-request' => [
                                'type' => \Laminas\Router\Http\Literal::class,
                                'options' => [
                                    'route' => '/access-request',
                                    'defaults' => [
                                        '__NAMESPACE__' => 'Access\Controller\Site',
                                        'controller' => Controller\Site\GuestBoardController::class,
                                        'action' => 'browse',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'admin' => [
                'child_routes' => [
                    'access-request' => [
                        'type' => \Laminas\Router\Http\Literal::class,
                        'options' => [
                            'route' => '/access-request',
                            'defaults' => [
                                '__NAMESPACE__' => 'Access\Controller\Admin',
                                'controller' => Controller\Admin\RequestController::class,
                                'action' => 'browse',
                            ],
                        ],
                        'may_terminate' => true,
                        'child_routes' => [
                            'default' => [
                                'type' => \Laminas\Router\Http\Segment::class,
                                'options' => [
                                    'route' => '/:action',
                                    'constraints' => [
                                        'action' => '[a-zA-Z][a-zA-Z0-9_-]*',
                                    ],
                                    'defaults' => [
                                        'action' => 'browse',
                                    ],
                                ],
                            ],
                            'id' => [
                                'type' => \Laminas\Router\Http\Segment::class,
                                'options' => [
                                    'route' => '/:id[/:action]',
                                    'constraints' => [
                                        'action' => '[a-zA-Z][a-zA-Z0-9_-]*',
                                        'id' => '\d+',
                                    ],
                                    'defaults' => [
                                        'action' => 'show',
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'access-log' => [
                        'type' => \Laminas\Router\Http\Literal::class,
                        'options' => [
                            'route' => '/access-log',
                            'defaults' => [
                                '__NAMESPACE__' => 'Access\Controller\Admin',
                                'controller' => Controller\Admin\LogController::class,
                                'action' => 'browse',
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
    'navigation' => [
        'AdminModule' => [
            'access' => [
                'label' => 'Accesses', // @translate
                'class' => 'o-icon- fa-key',
                'route' => 'admin/access-request',
                'admin_section' => 'users',
                'pages' => [
                    [
                        'label' => 'Requests', // @translate
                        'route' => 'admin/access-request/default',
                        'pages' => [
                            [
                                'route' => 'admin/access-request/default',
                                'visible' => false,
                            ],
                            [
                                'route' => 'admin/access-request/id',
                                'visible' => false,
                            ],
                        ],
                    ],
                    [
                        'label' => 'Logs', // @translate
                        'route' => 'admin/access-log',
                    ],
                ],
            ],
        ],
    ],
    'column_types' => [
        'invokables' => [
            'accessLevel' => ColumnType\AccessLevel::class,
            'embargoDate' => ColumnType\EmbargoDate::class,
            'isUnderEmbargo' => ColumnType\IsUnderEmbargo::class,
        ],
    ],
    'browse_defaults' => [
        'admin' => [
            'access_requests' => [
                'sort_by' => 'created',
                'sort_order' => 'desc',
            ],
        ],
        'site' => [
            'access_requests' => [
                'sort_by' => 'created',
                'sort_order' => 'desc',
            ],
        ],
    ],
    'translator' => [
        'translation_file_patterns' => [
            [
                'type' => \Laminas\I18n\Translator\Loader\Gettext::class,
                'base_dir' => dirname(__DIR__) . '/language',
                'pattern' => '%s.mo',
                'text_domain' => null,
            ],
        ],
    ],
    'js_translate_strings' => [
        'Access', // @translate
        'The resource or the access doesn’t exist.', // @translate
        'Something went wrong', // @translate
        '[Untitled]', // @translate
        'Add a rule', // @translate
        'Edit as a text list', // @translate
        'Edit as rules', // @translate
        'Copy item sets', // @translate
        'Paste item sets', // @translate
        'Remove', // @translate
    ],
    'common' => [
        // The files are checked without session for anonymous visitors. The
        // path "/files/" is used when the rewrite rule of the htaccess is used,
        // because the url is not modified.
        'session_free_paths' => [
            '/access/files/',
            '/files/',
        ],
    ],
    'access' => [
        'config' => [
            'access_property' => false,

            // The property level may be dcterms:accessRights, curation:access or anything else.
            'access_property_level' => 'dcterms:accessRights',
            'access_property_levels' => [
                // \Access\Entity\AccessStatus is not available during
                // install/update, so use strings as key.
                'free' => 'free',
                'reserved' => 'reserved',
                'protected' => 'protected',
                'forbidden' => 'forbidden',
            ],
            'access_property_level_datatype' => null,

            'access_property_embargo_start' => 'curation:embargo',
            'access_property_embargo_end' => 'curation:embargo',

            'access_property_show_in_advanced_tab' => false,

            // Skip .htaccess management entirely (manual Apache configuration).
            'access_htaccess_skip' => false,
            // Flags used in the managed RewriteRule.
            // Automatically synced from the existing rule when .htaccess is read.
            // Default "NC,L". Use "P" behind a reverse proxy (requires mod_proxy).
            'access_htaccess_flags' => 'NC,L',
            // Types of files protected via .htaccess. Empty means not managed by module.
            'access_htaccess_types' => [],
            // Custom file paths to protect (for DerivativeMedia, etc.).
            'access_htaccess_custom_types' => '',

            // True means that notices are protected, not only media contents (files).
            'access_full' => false,

            'access_modes' => [
                // 'ip',
                'auth_any',
                // 'auth_guest',
                // 'auth_external',
                // 'auth_cas',
                // 'auth_ldap',
                // 'auth_sso',
                // 'auth_sso_idp',
                // 'email_regex',
                // 'user',
                // 'email',
                // 'token',
            ],


            // Access-scope rules, edited as item sets in the config form and
            // normalized on save: keyed by source, each entry keeps the source
            // field, the allow/forbid item set ids, and, for ip, the numberized
            // cidr range. The resolver reads them directly, so there is no
            // separate resolved setting.
            'access_ip_rules' => [
                /*
                '123.45.68.0/24' => [
                    'source' => '123.45.68.0/24',
                    'ipv6' => false,
                    'low' => 2066564096,
                    'high' => 2066564351,
                    'allow' => [2],
                    'forbid' => [3],
                ],
                */
            ],
            'access_auth_sso_idp_rules' => [
                /*
                'idp.example.org' => [
                    'source' => 'idp.example.org',
                    'allow' => [item set ids],
                    'forbid' => [item set ids],
                ],
                */
            ],

            'access_email_regex' => '',

            'access_embargo_bypass' => false,
            'access_embargo_ended_level' => 'free',
            'access_embargo_ended_date' => 'keep',

            // Off by default: an embargo is per-resource.
            // Set to true to make an embargo cascade item set > item > media
            // the same way the access level does.
            // Always checked independently from the level.
            'access_embargo_cascade' => false,

            // Hidden value.
            'access_cron_last' => 0,
        ],
        'site_settings' => [
            'access_label' => '',
            'access_label_guest' => '',
            'access_placement' => [],
        ],
        'settings' => [
            'access_message_send' => true,
            'access_reply_to_email' => '',
            'access_reply_subject' => 'Reply to your access request on {main_title}', // @translate
            'access_reply_body' => <<<'MAIL'
                Hi {name},



                Sincerely,

                {main_title}
                {main_url}
                MAIL, // @translate
            'access_message_admin_subject' => 'New request status!', //@translate
            'access_message_admin_request_created' => 'A user or visitor requested to access resource {resource}. Please, check request dashboard.', //@translate
            'access_message_admin_request_updated' => 'A user or visitor updated the request to access a resource {resource}. Please, check request dashboard.', //@translate
            'access_message_user_subject' => 'New request status!', //@translate
            'access_message_user_request_created' => 'Your request to access resource {resource} is sent to administrator. You will be informed soon about it.', //@translate
            'access_message_user_request_accepted' => 'Your request to access resource {resource} was accepted.', //@translate
            'access_message_user_request_rejected' => 'Your request to access resource {resource} was rejected.', //@translate
            'access_message_visitor_subject' => 'New request status!', //@translate
            'access_message_visitor_request_created' => 'Your request to access resource {resource} is sent to administrator. You will be inform when your request will change.', //@translate
            'access_message_visitor_request_accepted' => 'Your request to access resource {resource} was accepted. You will be able to access it after clicking {session_url}.', //@translate
            'access_message_visitor_request_rejected' => 'Your request to access resource {resource} was rejected.', //@translate
            'access_message_access_text' => 'This resource is not available for now. Contact the webmaster.', //@translate
        ],
        'block_settings' => [
            'accessRequest' => [
                'consent_label' => 'By submitting this form, I accept the policy for processing my personal data.', // @translate
                'fields' => [],
            ],
        ],
    ],
    // Rules of the module JobQueue, used only when it is installed: the
    // periodic jobs are not queued twice.
    'jobqueue' => [
        'jobs' => [
            'Access\Job\AccessEmbargoUpdate' => [
            ],
            'Access\Job\AccessStatusAudit' => [
            ],
        ],
    ],
];
