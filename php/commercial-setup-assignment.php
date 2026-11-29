<?php
declare(strict_types=1);

function demoSetupAssignment(PDO $db,int $request): ?array
{
    $q=$db->prepare('SELECT * FROM commercial_demo_setup_assignment WHERE request_id=?');$q->execute([$request]);return $q->fetch()?:null;
}

/** A portal identity is never an ERP or commercial administrator identity. */
function demoClientSetupVisible(PDO $db,int $request,int $client): bool
{
    $q=$db->prepare("SELECT r.id FROM commercial_demo_requests r
        JOIN commercial_portal_accounts p ON p.id=r.portal_account_id
        JOIN commercial_demo_setup_assignment a ON a.request_id=r.id
        JOIN commercial_demo_setup s ON s.request_id=r.id
        JOIN commercial_demo_environments e ON e.request_id=r.id
        WHERE r.id=? AND r.portal_account_id=? AND p.active=1 AND r.status='approved'");
    $q->execute([$request,$client]);return (bool)$q->fetchColumn();
}
function demoClientSetupAllowed(PDO $db,int $request,int $client,bool $lock=false): bool
{
    $q=$db->prepare("SELECT r.id FROM commercial_demo_requests r
        JOIN commercial_portal_accounts p ON p.id=r.portal_account_id
        JOIN commercial_demo_setup_assignment a ON a.request_id=r.id
        JOIN commercial_demo_setup s ON s.request_id=r.id
        JOIN commercial_demo_environments e ON e.request_id=r.id
        JOIN platform_licenses l ON l.organization_id=e.organization_id
        WHERE r.id=? AND r.portal_account_id=? AND p.active=1 AND r.status='approved'
        AND a.configured_by='client' AND s.mode='guided' AND l.state='pending'".($lock?' FOR UPDATE':''));
    $q->execute([$request,$client]);return (bool)$q->fetchColumn();
}
