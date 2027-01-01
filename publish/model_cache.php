<?php

declare(strict_types=1);

return [
    'context' => ['enabled' => false, 'max_entries' => 1000, 'wait_timeout' => 5.0],
    'callback_query' => ['enabled' => false, 'max_depth' => 32, 'max_nodes' => 16384, 'model_types' => []],
    'query' => [
        'enabled' => false,
        'store' => null,
        'mode' => 'atomic',
        'metadata_wait_ms' => 1000,
        'load_lease_ms' => 30000,
        'namespace' => 'v1',
        'ttl' => 3600,
        'max_result_bytes' => 1048576,
        'max_context_bytes' => 4194304,
        'max_aliases' => 16,
        'max_tags' => 32,
    ],
    'redis' => ['enabled' => true],
    // Opt-in class list; unknown models retain upstream behavior.
    'models' => [],
    'metadata_provider' => \Hyperf\ModelCache\Metadata\MySqlMetadataProvider::class,
    'scope_provider' => \Hyperf\ModelCache\Metadata\SafeScopeProvider::class,
];
