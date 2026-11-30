<?php

namespace App\Support;

class AccessCatalogue
{
    /**
     * @return array<string, array{group: string, name: string, description: string}>
     */
    public static function permissions(): array
    {
        return [
            'customers.view' => ['group' => 'Customers', 'name' => 'View customers', 'description' => 'Search and open customer records in assigned brands.'],
            'customers.create' => ['group' => 'Customers', 'name' => 'Create customers', 'description' => 'Create individual and organisation records.'],
            'customers.update' => ['group' => 'Customers', 'name' => 'Update customers', 'description' => 'Edit customers, addresses, links and notes.'],
            'quotes.view' => ['group' => 'Quotations', 'name' => 'View quotations', 'description' => 'View quotations and insurer options.'],
            'quotes.create' => ['group' => 'Quotations', 'name' => 'Create quotations', 'description' => 'Create quotations.'],
            'policies.view' => ['group' => 'Policies', 'name' => 'View policies', 'description' => 'View policies, versions and transactions.'],
            'policies.create' => ['group' => 'Policies', 'name' => 'Create policies', 'description' => 'Create demonstration policies.'],
            'renewals.view' => ['group' => 'Renewals', 'name' => 'View renewals', 'description' => 'View the renewal worklist.'],
            'renewals.manage' => ['group' => 'Renewals', 'name' => 'Manage renewals', 'description' => 'Update renewal ownership and status.'],
            'tasks.view' => ['group' => 'Tasks', 'name' => 'View tasks', 'description' => 'View individual and team tasks.'],
            'tasks.manage' => ['group' => 'Tasks', 'name' => 'Manage tasks', 'description' => 'Create, assign and complete tasks.'],
            'communications.view' => ['group' => 'Communications', 'name' => 'View communications', 'description' => 'View conversations and communication history.'],
            'communications.manage' => ['group' => 'Communications', 'name' => 'Manage communications', 'description' => 'Record communication activity. Live sending is not enabled.'],
            'products.view' => ['group' => 'Products', 'name' => 'View products', 'description' => 'View the product catalogue.'],
            'products.manage' => ['group' => 'Products', 'name' => 'Manage products', 'description' => 'Maintain product catalogue records.'],
            'products.configure' => ['group' => 'Products', 'name' => 'Configure products', 'description' => 'Open the Product Control Centre for assigned brands. This does not change an external rating system.'],
            'manager.command_center.view' => ['group' => 'Management', 'name' => 'View the Manager Command Centre', 'description' => 'See operational counts, approval queues and insurer notices for assigned brands.'],
            'insurers.toggle' => ['group' => 'Products', 'name' => 'Set local insurer availability', 'description' => 'Suspend or restore an insurer for new business inside Eòlas. This does not call NVT or cancel policies.'],
            'insurer_agreements.view' => ['group' => 'Commercial', 'name' => 'View insurer agreements', 'description' => 'Read insurer agreements and special terms.'],
            'insurer_agreements.draft' => ['group' => 'Commercial', 'name' => 'Draft insurer agreements', 'description' => 'Prepare an insurer agreement. Drafts do not change premiums.'],
            'insurer_agreements.approve' => ['group' => 'Commercial', 'name' => 'Approve insurer agreements', 'description' => 'Approve another person\'s insurer agreement. Self-approval is refused.'],
            'insurer_agreements.publish' => ['group' => 'Commercial', 'name' => 'Publish insurer agreements', 'description' => 'Publish an approved agreement as a record. Publication does not call NVT or change a premium.'],
            'insurer_instructions.manage' => ['group' => 'Commercial', 'name' => 'Manage insurer instructions', 'description' => 'Record insurer instructions without deleting the previous version.'],
            'insurer_instructions.acknowledge' => ['group' => 'Commercial', 'name' => 'Acknowledge insurer instructions', 'description' => 'Mark an insurer instruction as read. Acknowledgement does not change a price.'],
            'reports.commercial' => ['group' => 'Reports', 'name' => 'View commercial reports', 'description' => 'See quote and policy counts separated by product. Missing finance figures stay hidden.'],
            'commercial_rules.view' => ['group' => 'Commercial', 'name' => 'View commercial rules', 'description' => 'Read fees, discounts, postcode rules and the rules preview.'],
            'commercial_rules.draft' => ['group' => 'Commercial', 'name' => 'Draft commercial rules', 'description' => 'Prepare a commercial rule. Drafts do not change premiums.'],
            'commercial_rules.validate' => ['group' => 'Commercial', 'name' => 'Validate commercial rules', 'description' => 'Check a draft for overlapping or contradictory rules.'],
            'commercial_rules.approve' => ['group' => 'Commercial', 'name' => 'Approve commercial rules', 'description' => 'Approve another person\'s commercial rule. Self-approval is refused.'],
            'commercial_rules.publish' => ['group' => 'Commercial', 'name' => 'Publish commercial rules', 'description' => 'Publish an approved local rule. Publication does not call NVT or change an issued policy.'],
            'commercial_rules.compliance' => ['group' => 'Commercial', 'name' => 'Compliance-approve rules', 'description' => 'Give compliance approval for geographic or risk eligibility changes.'],
            'underwriters.view' => ['group' => 'Underwriting', 'name' => 'View the underwriter directory', 'description' => 'See underwriter organisations and contacts for the selected broker. This does not send email.'],
            'underwriters.manage' => ['group' => 'Underwriting', 'name' => 'Maintain the underwriter directory', 'description' => 'Record underwriter organisations, contacts and appetite. This does not grant technical administration and does not send email.'],
            'email_intelligence.view' => ['group' => 'Underwriting', 'name' => 'View email intelligence', 'description' => 'Read imported underwriting correspondence for the selected broker. This does not connect a mailbox.'],
            'email_intelligence.review' => ['group' => 'Underwriting', 'name' => 'Review email intelligence', 'description' => 'Import sanitised samples and verify extracted fields. This does not connect a mailbox or call an external AI service.'],
            'intelligence.view' => ['group' => 'Eòlas Intelligence', 'name' => 'View Eòlas Intelligence', 'description' => 'See the daily plan and stored counts for the selected broker. This does not send records to an external model.'],
            'automations.manage' => ['group' => 'Eòlas Intelligence', 'name' => 'Manage automations', 'description' => 'Create and activate workflows. Workflows do not send customer email or bind cover.'],
            'pricing.view' => ['group' => 'Pricing', 'name' => 'View pricing studio', 'description' => 'View schemes. Live rating is not connected.'],
            'commercial.view' => ['group' => 'Commercial', 'name' => 'View commercial insurance', 'description' => 'View the commercial insurance workspace.'],
            'finance.view' => ['group' => 'Finance', 'name' => 'View finance', 'description' => 'View policy transactions. Card payments are not taken.'],
            'documents.view' => ['group' => 'Documents', 'name' => 'View documents', 'description' => 'View and download authorised documents.'],
            'documents.manage' => ['group' => 'Documents', 'name' => 'Manage documents', 'description' => 'Upload documents to private storage.'],
            'claims.view' => ['group' => 'Claims', 'name' => 'View claims and complaints', 'description' => 'View the claims and complaints register.'],
            'claims.manage' => ['group' => 'Claims', 'name' => 'Manage claims and complaints', 'description' => 'Record claims and complaints.'],
            'reports.view' => ['group' => 'Reports', 'name' => 'View reports', 'description' => 'View operational counts for the selected brand.'],
            'ai.use' => ['group' => 'Eòlas AI', 'name' => 'Use Eòlas AI', 'description' => 'Open Ask Eòlas. AI cannot perform operational actions.'],
            'users.view' => ['group' => 'Administration', 'name' => 'View users', 'description' => 'View staff, roles and brand access.'],
            'users.manage' => ['group' => 'Administration', 'name' => 'Manage users', 'description' => 'Create staff and assign roles and brands.'],
            'brands.view' => ['group' => 'Administration', 'name' => 'View brands', 'description' => 'View legal entities, brands, branches and teams.'],
            'brands.manage' => ['group' => 'Administration', 'name' => 'Manage brands', 'description' => 'Maintain brand records.'],
            'integrations.view' => ['group' => 'Administration', 'name' => 'View integrations', 'description' => 'View integration placeholders and mock status.'],
            'integrations.manage' => ['group' => 'Administration', 'name' => 'Manage integrations', 'description' => 'Review integration configuration. Live calls are disabled.'],
            'integrations.uat-rate' => ['group' => 'Administration', 'name' => 'Rate in UAT', 'description' => 'Submit diagnostic Open GI UAT Motor rating requests in development. This does not enable production rating, sale, payment, or back-office transfer.'],
            'integrations.open-gi-uat' => ['group' => 'Administration', 'name' => 'Comprehensive Open GI transfer', 'description' => 'Preview and send a comprehensive Open GI transfer from a quotation. This uses the configured Open GI endpoint and creates a prospect only. It does not change NVT rating, issue a policy, bind cover, or take payment.'],
            'settings.view' => ['group' => 'Administration', 'name' => 'View settings', 'description' => 'View platform settings.'],
            'settings.manage' => ['group' => 'Administration', 'name' => 'Manage settings', 'description' => 'Change platform settings.'],
        ];
    }

    /**
     * @return array<string, array{name: string, description: string, permissions: list<string>|string}>
     */
    public static function roles(): array
    {
        $view = array_values(array_filter(
            array_keys(self::permissions()),
            fn (string $permission): bool => str_ends_with($permission, '.view') || $permission === 'ai.use',
        ));

        return [
            'super-administrator' => [
                'name' => 'Super Administrator',
                'description' => 'Full access to every brand and setting.',
                'permissions' => '*',
            ],
            'group-administrator' => [
                'name' => 'Group Administrator',
                'description' => 'Administers assigned brands across the group.',
                'permissions' => '*',
            ],
            'branch-manager' => [
                'name' => 'Branch Manager',
                'description' => 'Runs a branch sales and service operation.',
                'permissions' => [
                    'customers.view', 'customers.create', 'customers.update',
                    'quotes.view', 'quotes.create', 'policies.view',
                    'renewals.view', 'renewals.manage', 'tasks.view', 'tasks.manage',
                    'communications.view', 'communications.manage', 'documents.view', 'documents.manage',
                    'claims.view', 'reports.view', 'reports.commercial', 'users.view', 'settings.view', 'settings.manage',
                    'manager.command_center.view', 'insurer_agreements.view', 'insurer_agreements.approve', 'insurer_agreements.publish',
                    'insurer_instructions.acknowledge', 'commercial_rules.view', 'commercial_rules.approve', 'commercial_rules.publish',
                    'underwriters.view', 'email_intelligence.view', 'intelligence.view', 'ai.use', 'automations.manage',
                ],
            ],
            'sales-manager' => [
                'name' => 'Sales Manager',
                'description' => 'Manages quotations and the sales team.',
                'permissions' => [
                    'customers.view', 'customers.create', 'customers.update',
                    'quotes.view', 'quotes.create', 'policies.view',
                    'tasks.view', 'tasks.manage', 'communications.view',
                    'documents.view', 'reports.view', 'reports.commercial', 'products.view', 'products.configure',
                    'settings.view', 'settings.manage', 'manager.command_center.view', 'insurers.toggle',
                    'insurer_agreements.view', 'insurer_agreements.draft', 'insurer_instructions.manage',
                    'commercial_rules.view', 'commercial_rules.draft', 'commercial_rules.validate',
                    'underwriters.view', 'underwriters.manage', 'email_intelligence.view', 'email_intelligence.review', 'intelligence.view', 'ai.use', 'automations.manage',
                ],
            ],
            'product-manager' => [
                'name' => 'Product Manager',
                'description' => 'Configures commercial records for assigned products without changing external rating.',
                'permissions' => [
                    'customers.view', 'quotes.view', 'policies.view', 'products.view', 'products.configure',
                    'pricing.view', 'insurers.toggle', 'insurer_agreements.view', 'insurer_agreements.draft',
                    'insurer_instructions.manage', 'manager.command_center.view', 'reports.view', 'reports.commercial',
                    'commercial_rules.view', 'commercial_rules.draft', 'commercial_rules.validate',
                    'underwriters.view', 'underwriters.manage', 'email_intelligence.view', 'email_intelligence.review', 'intelligence.view', 'ai.use', 'automations.manage',
                ],
            ],
            'sales-agent' => [
                'name' => 'Sales Agent',
                'description' => 'Creates customers and quotations. Cannot add staff.',
                'permissions' => [
                    'customers.view', 'customers.create', 'customers.update',
                    'quotes.view', 'quotes.create', 'policies.view',
                    'tasks.view', 'tasks.manage', 'communications.view', 'documents.view', 'products.view',
                    'insurer_instructions.acknowledge', 'underwriters.view', 'intelligence.view', 'ai.use',
                ],
            ],
            'renewals-agent' => [
                'name' => 'Renewals Agent',
                'description' => 'Works the renewal list. Cannot add staff.',
                'permissions' => [
                    'customers.view', 'quotes.view', 'policies.view',
                    'renewals.view', 'renewals.manage', 'tasks.view', 'tasks.manage',
                    'communications.view', 'documents.view', 'intelligence.view', 'ai.use',
                ],
            ],
            'trainee' => [
                'name' => 'Trainee',
                'description' => 'Creates quotations while learning. Cannot add staff or change prices.',
                'permissions' => [
                    'customers.view', 'customers.create', 'quotes.view', 'quotes.create',
                    'tasks.view', 'documents.view', 'products.view',
                ],
            ],
            'team-leader' => [
                'name' => 'Team Leader',
                'description' => 'Leads a team’s quotations. Cannot add staff.',
                'permissions' => [
                    'customers.view', 'customers.create', 'customers.update',
                    'quotes.view', 'quotes.create', 'policies.view',
                    'renewals.view', 'tasks.view', 'tasks.manage',
                    'communications.view', 'documents.view', 'reports.view', 'products.view',
                    'insurer_instructions.acknowledge', 'intelligence.view', 'ai.use',
                ],
            ],
            'department-head' => [
                'name' => 'Department Head',
                'description' => 'Runs a department, and can add staff for the brands they can access.',
                'permissions' => [
                    'customers.view', 'customers.create', 'customers.update',
                    'quotes.view', 'quotes.create', 'policies.view',
                    'renewals.view', 'renewals.manage', 'tasks.view', 'tasks.manage',
                    'communications.view', 'communications.manage', 'documents.view', 'documents.manage',
                    'claims.view', 'reports.view', 'reports.commercial', 'products.view',
                    'manager.command_center.view', 'insurer_instructions.acknowledge', 'intelligence.view', 'ai.use', 'automations.manage',
                    'users.view', 'users.manage',
                ],
            ],
            'manager' => [
                'name' => 'Manager',
                'description' => 'Runs sales for the brands they can access, and can add staff.',
                'permissions' => [
                    'customers.view', 'customers.create', 'customers.update',
                    'quotes.view', 'quotes.create', 'policies.view',
                    'renewals.view', 'tasks.view', 'tasks.manage', 'communications.view',
                    'documents.view', 'reports.view', 'reports.commercial', 'products.view', 'products.configure',
                    'settings.view', 'manager.command_center.view', 'insurers.toggle',
                    'insurer_agreements.view', 'insurer_instructions.manage',
                    'commercial_rules.view', 'underwriters.view', 'intelligence.view', 'ai.use', 'automations.manage',
                    'users.view', 'users.manage', 'integrations.open-gi-uat',
                ],
            ],
            'director' => [
                'name' => 'Director',
                'description' => 'Sees the operation across assigned brands, and can add staff.',
                'permissions' => [
                    'customers.view', 'quotes.view', 'policies.view', 'renewals.view',
                    'tasks.view', 'communications.view', 'documents.view', 'claims.view',
                    'reports.view', 'reports.commercial', 'finance.view', 'products.view',
                    'manager.command_center.view', 'insurer_agreements.view', 'commercial_rules.view',
                    'underwriters.view', 'intelligence.view', 'ai.use', 'users.view', 'users.manage', 'settings.view',
                ],
            ],
            'underwriter' => [
                'name' => 'Underwriter',
                'description' => 'Reviews risk, appetite and underwriting correspondence. Does not publish prices.',
                'permissions' => [
                    'customers.view', 'quotes.view', 'policies.view', 'products.view',
                    'underwriters.view', 'underwriters.manage',
                    'email_intelligence.view', 'email_intelligence.review', 'intelligence.view', 'ai.use',
                    'claims.view', 'documents.view',
                ],
            ],
            'claims-handler' => [
                'name' => 'Claims Handler',
                'description' => 'Records claims and complaints. Cannot add staff.',
                'permissions' => [
                    'customers.view', 'policies.view', 'claims.view', 'claims.manage',
                    'documents.view', 'communications.view', 'tasks.view', 'tasks.manage', 'intelligence.view', 'ai.use',
                ],
            ],
            'customer-service' => [
                'name' => 'Customer Services',
                'description' => 'Handles customer care and complaints. Cannot add staff.',
                'permissions' => [
                    'customers.view', 'customers.update', 'policies.view',
                    'tasks.view', 'tasks.manage', 'communications.view', 'communications.manage',
                    'documents.view', 'claims.view', 'claims.manage', 'intelligence.view', 'ai.use',
                ],
            ],
            'finance' => [
                'name' => 'Finance',
                'description' => 'Views transactions and documents. Cannot take card payments or add staff.',
                'permissions' => [
                    'customers.view', 'policies.view', 'finance.view', 'documents.view', 'reports.view', 'reports.commercial',
                    'manager.command_center.view', 'insurer_agreements.view', 'commercial_rules.view', 'intelligence.view',
                ],
            ],
            'compliance' => [
                'name' => 'Compliance',
                'description' => 'Reviews records, complaints and audit history. Cannot add staff.',
                'permissions' => [
                    'customers.view', 'quotes.view', 'policies.view', 'claims.view', 'claims.manage',
                    'reports.view', 'reports.commercial', 'communications.view', 'documents.view', 'settings.view', 'ai.use',
                    'manager.command_center.view', 'insurer_agreements.view', 'insurer_agreements.approve', 'insurer_instructions.manage',
                    'commercial_rules.view', 'commercial_rules.compliance', 'underwriters.view',
                    'email_intelligence.view', 'email_intelligence.review', 'intelligence.view',
                ],
            ],
            'read-only' => [
                'name' => 'Read Only',
                'description' => 'Views authorised records without changing them.',
                'permissions' => $view,
            ],
        ];
    }

    /**
     * Roles offered when staff are created or edited, grouped for the form.
     * Older titles such as Branch Manager stay on existing accounts and are not offered again.
     *
     * @return array<string, list<string>>
     */
    public static function roleGroups(): array
    {
        return [
            'Sales and service' => ['trainee', 'sales-agent', 'renewals-agent', 'customer-service', 'claims-handler'],
            'Management' => ['team-leader', 'manager', 'department-head', 'director'],
            'Specialist' => ['underwriter', 'compliance', 'finance'],
            'Administration' => ['super-administrator'],
        ];
    }

    /**
     * @return list<string>
     */
    public static function assignableRoleSlugs(): array
    {
        return array_merge(...array_values(self::roleGroups()));
    }
}
