<?php

return [
    'name' => 'Eòlas',
    'legal_name' => 'Riviera Insurance Group',
    'display_timezone' => 'Europe/London',
    'renewal_horizon_days' => (int) env('EOLAS_RENEWAL_HORIZON_DAYS', 60),
    'duplicate_threshold' => (int) env('EOLAS_DUPLICATE_THRESHOLD', 35),
    'demo_password' => env('EOLAS_DEMO_PASSWORD', 'password'),
    'quote_fixtures' => (bool) env('EOLAS_QUOTE_FIXTURES', false),
    'duplicate_rules' => [
        'email' => 50,
        'company_number' => 80,
        'mobile' => 40,
        'phone' => 40,
        'last_name_postcode' => 35,
    ],
    'branding' => [
        'primary' => env('EOLAS_PRIMARY', '#0a5769'),
        'logo' => 'brand/eolas-logo.jpg',
        'icon' => 'brand/eolas-icon.png',
    ],
    'navigation' => [
        [
            'label' => 'Workspace',
            'items' => [
                ['label' => 'Dashboard', 'route' => 'dashboard', 'permission' => null, 'icon' => 'home'],
                ['label' => 'Customers', 'route' => 'customers.index', 'permission' => 'customers.view', 'icon' => 'users'],
                ['label' => 'Quotes & Sales', 'route' => 'quotations.index', 'permission' => 'quotes.view', 'icon' => 'quote'],
                ['label' => 'Needs an agent', 'route' => 'quotations.intervention', 'permission' => 'quotes.view', 'icon' => 'task', 'when' => 'online_private_car'],
                ['label' => 'Policies', 'route' => 'policies.index', 'permission' => 'policies.view', 'icon' => 'policy'],
                ['label' => 'Renewals', 'route' => 'renewals.index', 'permission' => 'renewals.view', 'icon' => 'renew'],
            ],
        ],
        [
            'label' => 'My Work',
            'items' => [
                ['label' => 'My Tasks', 'route' => 'tasks.index', 'permission' => 'tasks.view', 'icon' => 'task'],
                ['label' => 'Notifications', 'route' => 'notifications.index', 'permission' => null, 'icon' => 'chat'],
                ['label' => 'Communications', 'route' => 'communications.index', 'permission' => 'communications.view', 'icon' => 'chat'],
            ],
        ],
        [
            'label' => 'Insurance',
            'items' => [
                ['label' => 'Products', 'route' => 'products.index', 'permission' => 'products.view', 'icon' => 'box'],
                ['label' => 'Insurers & Underwriters', 'route' => 'underwriters.index', 'permission' => 'underwriters.view', 'icon' => 'building'],
                ['label' => 'Claims', 'route' => 'claims.index', 'permission' => 'claims.view', 'icon' => 'claim'],
                ['label' => 'Documents', 'route' => 'documents.index', 'permission' => 'documents.view', 'icon' => 'file'],
                ['label' => 'Email intelligence', 'route' => 'email-intelligence.index', 'permission' => 'email_intelligence.view', 'icon' => 'chat'],
            ],
        ],
        [
            'label' => 'Intelligence',
            'items' => [
                ['label' => 'Eòlas Intelligence', 'route' => 'intelligence.index', 'permission' => 'intelligence.view', 'icon' => 'chart'],
                ['label' => 'Ask Eòlas', 'route' => 'ai.index', 'permission' => 'ai.use', 'icon' => 'spark'],
                ['label' => 'AI Hub', 'route' => 'ai.hub', 'permission' => 'intelligence.view', 'icon' => 'spark'],
            ],
        ],
        [
            'label' => 'Management',
            'items' => [
                ['label' => 'Command Centre', 'route' => 'command-centre.index', 'permission' => 'manager.command_center.view', 'icon' => 'chart'],
                ['label' => 'Product control', 'route' => 'product-control.index', 'permission' => 'products.configure', 'icon' => 'sliders'],
                ['label' => 'Pricing Studio', 'route' => 'pricing.index', 'permission' => 'pricing.view', 'icon' => 'sliders'],
                ['label' => 'Commercial Insurance', 'route' => 'commercial.index', 'permission' => 'commercial.view', 'icon' => 'building'],
                ['label' => 'Finance', 'route' => 'finance.index', 'permission' => 'finance.view', 'icon' => 'finance'],
                ['label' => 'Reports', 'route' => 'reports.index', 'permission' => 'reports.view', 'icon' => 'chart'],
            ],
        ],
        [
            'label' => 'Administration',
            'items' => [
                ['label' => 'Users & Teams', 'route' => 'users.index', 'permission' => 'users.view', 'icon' => 'team'],
                ['label' => 'Brands', 'route' => 'brands.index', 'permission' => 'brands.view', 'icon' => 'brand'],
                ['label' => 'Integrations', 'route' => 'integrations.index', 'permission' => 'integrations.view', 'icon' => 'link'],
                ['label' => 'Settings', 'route' => 'settings.index', 'permission' => 'settings.view', 'icon' => 'settings'],
                ['label' => 'Quote & Buy', 'route' => 'quote.home', 'permission' => null, 'icon' => 'quote', 'target' => '_blank'],
            ],
        ],
    ],
];
