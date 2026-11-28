<?php
declare(strict_types=1);

return static function (PDO $db): void {
    // Global bridge: commercial identities and organizations span operational companies.
    $db->exec("CREATE TABLE IF NOT EXISTS commercial_demo_environments (
        request_id BIGINT UNSIGNED PRIMARY KEY,portal_account_id BIGINT UNSIGNED NOT NULL,
        organization_id BIGINT UNSIGNED NOT NULL,company_id INT UNSIGNED NOT NULL,user_id INT UNSIGNED NOT NULL,
        prepared_by BIGINT UNSIGNED NOT NULL,created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY commercial_environment_org(organization_id),
        KEY commercial_environment_account(portal_account_id),
        CONSTRAINT demo_environment_request FOREIGN KEY(request_id) REFERENCES commercial_demo_requests(id),
        CONSTRAINT demo_environment_org FOREIGN KEY(organization_id) REFERENCES platform_organizations(id),
        CONSTRAINT demo_environment_company FOREIGN KEY(company_id) REFERENCES business_company(id),
        CONSTRAINT demo_environment_user FOREIGN KEY(user_id) REFERENCES auth_users(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
};
