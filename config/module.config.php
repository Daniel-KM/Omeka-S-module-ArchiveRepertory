<?php declare(strict_types=1);

namespace ArchiveRepertory;

return [
    'service_manager' => [
        'factories' => [
            'ArchiveRepertory\FileManager' => Service\FileManagerFactory::class,
            'ArchiveRepertory\FileWriter' => Service\FileWriterFactory::class,
        ],
    ],
    'view_manager' => [
        'template_path_stack' => [
            dirname(__DIR__) . '/view',
        ],
    ],
    'view_helpers' => [
        'invokables' => [
            'checkUnicodeInstallation' => View\Helper\CheckUnicodeInstallation::class,
        ],
    ],
    'form_elements' => [
        'factories' => [
            Form\ConfigForm::class => Service\Form\ConfigFormFactory::class,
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
    // Used only when the module JobQueue is installed.
    'jobqueue' => [
        'jobs' => [
            Job\MoveItemFiles::class => [
                'group' => 'default',
                'resume' => 10,
            ],
        ],
    ],
    'archiverepertory' => [
        // Ingesters that modify the storage id and location of files.
        // Other modules can add their own ingesters.
        // Note: the config is merged in the alphabetic order of modules.
        'ingesters' => [
            // An empty array means that the thumbnail types / paths in config
            // and the default extension ("jpg") will be used.
            // See the module Image Server for a full example.
            'upload' => [],
            'url' => [],
            // Module EasyAdmin.
            'bulk_upload' => [],
            'bulk_uploaded' => [],
            // Module FileSideload.
            'sideload' => [],
            'sideload_dir' => [],
        ],
        'config' => [
            // Item sets options.
            'archiverepertory_item_set_folder' => '',
            'archiverepertory_item_set_prefix' => '',
            'archiverepertory_item_set_convert' => 'full',

            // Items options.
            'archiverepertory_item_folder' => 'id',
            'archiverepertory_item_prefix' => '',
            'archiverepertory_item_convert' => 'full',

            // Media options.
            'archiverepertory_media_convert' => 'full',

            // Other options.
            'archiverepertory_keep_parenthesis' => false,
            'archiverepertory_background_threshold' => 50,
        ],
    ],
];
