<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Network\Http\Controllers\NetworkAclController;
use Modules\Network\Http\Controllers\NetworkController;
use Modules\Network\Http\Controllers\PrivateGatewayController;
use Modules\Network\Http\Controllers\PublicIpController;
use Modules\Network\Http\Controllers\RemoteAccessVpnController;
use Modules\Network\Http\Controllers\SecurityGroupController;
use Modules\Network\Http\Controllers\VpcController;
use Modules\Network\Http\Controllers\VpnController;

// Mounted under /api/v1 with the API middleware (NetworkServiceProvider); Laravel resource routes.
Route::middleware(['auth:sanctum', 'verified'])->prefix('/organizations/{organization}')->whereUuid('organization')->group(function (): void {
    Route::post('/networks/estimate', [NetworkController::class, 'estimate'])->middleware('throttle:60,1')->name('api.v1.networks.estimate');
    Route::apiResource('networks', NetworkController::class)->only(['index', 'store', 'show', 'update', 'destroy'])
        ->names('api.v1.networks')->middlewareFor('store', ['billing.ready', 'throttle:20,1'])->middlewareFor('destroy', 'throttle:30,1')
        ->where(['network' => '[0-9a-f-]{36}']);
    Route::prefix('/networks/{network}')->whereUuid('network')->name('api.v1.networks.')->middleware('throttle:30,1')->group(function (): void {
        Route::post('/billing', [NetworkController::class, 'billing'])->middleware('billing.ready')->name('billing');
        Route::delete('/billing-switch', [NetworkController::class, 'cancelBillingSwitch'])->name('billing-switch');
        Route::post('/restart', [NetworkController::class, 'restart'])->name('restart');
        Route::get('/egress-rules', [NetworkController::class, 'egressRules'])->name('egress-rules.index');
        Route::post('/egress-rules', [NetworkController::class, 'addEgressRule'])->name('egress-rules.store');
    });
    Route::get('/security-groups', [SecurityGroupController::class, 'index'])->name('api.v1.security-groups.index');
    Route::post('/security-groups', [SecurityGroupController::class, 'store'])->middleware('throttle:20,1')->name('api.v1.security-groups.store');
    Route::get('/security-groups/{security_group}', [SecurityGroupController::class, 'show'])->whereUuid('security_group')->name('api.v1.security-groups.show');
    Route::patch('/security-groups/{security_group}', [SecurityGroupController::class, 'update'])->whereUuid('security_group')->middleware('throttle:20,1')->name('api.v1.security-groups.update');
    Route::delete('/security-groups/{security_group}', [SecurityGroupController::class, 'destroy'])->whereUuid('security_group')->middleware('throttle:20,1')->name('api.v1.security-groups.destroy');
    Route::post('/security-groups/{security_group}/rules', [SecurityGroupController::class, 'addRule'])->whereUuid('security_group')->middleware('throttle:30,1')->name('api.v1.security-groups.rules.store');
    Route::delete('/security-group-rules/{security_group_rule}', [SecurityGroupController::class, 'removeRule'])->whereUuid('security_group_rule')->middleware('throttle:30,1')->name('api.v1.security-group-rules.destroy');
    Route::delete('/egress-rules/{egress_rule}', [NetworkController::class, 'deleteEgressRule'])->whereUuid('egress_rule')->middleware('throttle:30,1')->name('api.v1.egress-rules.destroy');
    // VPCs and their tiers (docs/NETWORKING.md, VPCs); a tier is deleted as a network.
    Route::apiResource('vpcs', VpcController::class)->only(['index', 'store', 'show', 'update', 'destroy'])
        ->names('api.v1.vpcs')->middlewareFor('store', ['billing.ready', 'throttle:20,1'])->middlewareFor('destroy', 'throttle:30,1')
        ->where(['vpc' => '[0-9a-f-]{36}']);
    Route::post('/vpcs/{vpc}/restart', [VpcController::class, 'restart'])->whereUuid('vpc')->middleware('throttle:30,1')->name('api.v1.vpcs.restart');
    // A VPC tier's network ACL (docs/NETWORKING.md, VPCs).
    Route::get('/networks/{network}/acl', [NetworkAclController::class, 'index'])->whereUuid('network')->name('api.v1.networks.acl.index');
    Route::post('/networks/{network}/acl/rules', [NetworkAclController::class, 'store'])->whereUuid('network')->middleware('throttle:30,1')->name('api.v1.networks.acl.rules.store');
    Route::put('/networks/{network}/acl', [NetworkAclController::class, 'replace'])->whereUuid('network')->middleware('throttle:30,1')->name('api.v1.networks.acl.update');
    Route::get('/vpcs/{vpc}/private-gateways', [PrivateGatewayController::class, 'index'])->whereUuid('vpc')->name('api.v1.vpcs.private-gateways.index');
    Route::post('/vpcs/{vpc}/private-gateways', [PrivateGatewayController::class, 'store'])->whereUuid('vpc')->middleware('throttle:20,1')->name('api.v1.vpcs.private-gateways.store');
    Route::delete('/private-gateways/{private_gateway}', [PrivateGatewayController::class, 'destroy'])->whereUuid('private_gateway')->middleware('throttle:20,1')->name('api.v1.private-gateways.destroy');
    Route::post('/private-gateways/{private_gateway}/static-routes', [PrivateGatewayController::class, 'storeRoute'])->whereUuid('private_gateway')->middleware('throttle:30,1')->name('api.v1.private-gateways.static-routes.store');
    Route::delete('/static-routes/{static_route}', [PrivateGatewayController::class, 'destroyRoute'])->whereUuid('static_route')->middleware('throttle:30,1')->name('api.v1.static-routes.destroy');
    Route::get('/networks/{network}/remote-access-vpn', [RemoteAccessVpnController::class, 'ofNetwork'])->whereUuid('network')->name('api.v1.networks.remote-access-vpn.show');
    Route::post('/networks/{network}/remote-access-vpn', [RemoteAccessVpnController::class, 'enableOnNetwork'])->whereUuid('network')->middleware(['billing.ready', 'throttle:20,1'])->name('api.v1.networks.remote-access-vpn.store');
    Route::get('/vpcs/{vpc}/remote-access-vpn', [RemoteAccessVpnController::class, 'ofVpc'])->whereUuid('vpc')->name('api.v1.vpcs.remote-access-vpn.show');
    Route::post('/vpcs/{vpc}/remote-access-vpn', [RemoteAccessVpnController::class, 'enableOnVpc'])->whereUuid('vpc')->middleware(['billing.ready', 'throttle:20,1'])->name('api.v1.vpcs.remote-access-vpn.store');
    Route::get('/remote-access-vpns', [RemoteAccessVpnController::class, 'index'])->name('api.v1.remote-access-vpns.index');
    Route::delete('/remote-access-vpns/{remote_access_vpn}', [RemoteAccessVpnController::class, 'destroy'])->whereUuid('remote_access_vpn')->middleware('throttle:20,1')->name('api.v1.remote-access-vpns.destroy');
    Route::get('/vpn-users', [RemoteAccessVpnController::class, 'users'])->name('api.v1.vpn-users.index');
    Route::post('/vpn-users', [RemoteAccessVpnController::class, 'storeUser'])->middleware('throttle:20,1')->name('api.v1.vpn-users.store');
    Route::delete('/vpn-users/{vpn_user}', [RemoteAccessVpnController::class, 'destroyUser'])->whereUuid('vpn_user')->middleware('throttle:20,1')->name('api.v1.vpn-users.destroy');
    Route::get('/vpcs/{vpc}/vpn', [VpnController::class, 'show'])->whereUuid('vpc')->name('api.v1.vpcs.vpn.show');
    Route::post('/vpcs/{vpc}/vpn-gateway', [VpnController::class, 'enableGateway'])->whereUuid('vpc')->middleware('throttle:20,1')->name('api.v1.vpcs.vpn-gateway.store');
    Route::delete('/vpn-gateways/{vpn_gateway}', [VpnController::class, 'deleteGateway'])->whereUuid('vpn_gateway')->middleware('throttle:20,1')->name('api.v1.vpn-gateways.destroy');
    Route::post('/vpcs/{vpc}/vpn-connections', [VpnController::class, 'connect'])->whereUuid('vpc')->middleware(['billing.ready', 'throttle:20,1'])->name('api.v1.vpcs.vpn-connections.store');
    Route::post('/vpn-connections/{vpn_connection}/reset', [VpnController::class, 'reset'])->whereUuid('vpn_connection')->middleware('throttle:20,1')->name('api.v1.vpn-connections.reset');
    Route::delete('/vpn-connections/{vpn_connection}', [VpnController::class, 'disconnect'])->whereUuid('vpn_connection')->middleware('throttle:20,1')->name('api.v1.vpn-connections.destroy');
    Route::get('/vpn-customer-gateways', [VpnController::class, 'customerGateways'])->name('api.v1.vpn-customer-gateways.index');
    Route::post('/vpn-customer-gateways', [VpnController::class, 'storeCustomerGateway'])->middleware('throttle:20,1')->name('api.v1.vpn-customer-gateways.store');
    Route::put('/vpn-customer-gateways/{customer_gateway}', [VpnController::class, 'updateCustomerGateway'])->whereUuid('customer_gateway')->middleware('throttle:20,1')->name('api.v1.vpn-customer-gateways.update');
    Route::get('/site-to-site-vpn', [VpnController::class, 'overview'])->name('api.v1.site-to-site-vpn.index');
    Route::delete('/vpn-customer-gateways/{customer_gateway}', [VpnController::class, 'deleteCustomerGateway'])->whereUuid('customer_gateway')->middleware('throttle:20,1')->name('api.v1.vpn-customer-gateways.destroy');
    Route::get('/acl-lists', [NetworkAclController::class, 'all'])->name('api.v1.acl-lists.index');
    Route::get('/vpcs/{vpc}/acl-lists', [NetworkAclController::class, 'lists'])->whereUuid('vpc')->name('api.v1.vpcs.acl-lists.index');
    Route::post('/vpcs/{vpc}/acl-lists', [NetworkAclController::class, 'storeList'])->whereUuid('vpc')->middleware('throttle:30,1')->name('api.v1.vpcs.acl-lists.store');
    Route::patch('/acl-lists/{acl_list}', [NetworkAclController::class, 'updateList'])->whereUuid('acl_list')->middleware('throttle:30,1')->name('api.v1.acl-lists.update');
    Route::delete('/acl-lists/{acl_list}', [NetworkAclController::class, 'destroyList'])->whereUuid('acl_list')->middleware('throttle:30,1')->name('api.v1.acl-lists.destroy');
    Route::post('/acl-lists/{acl_list}/rules', [NetworkAclController::class, 'storeListRule'])->whereUuid('acl_list')->middleware('throttle:30,1')->name('api.v1.acl-lists.rules.store');
    Route::patch('/network-acl-rules/{network_acl_rule}', [NetworkAclController::class, 'update'])->whereUuid('network_acl_rule')->middleware('throttle:30,1')->name('api.v1.network-acl-rules.update');
    Route::delete('/network-acl-rules/{network_acl_rule}', [NetworkAclController::class, 'destroy'])->whereUuid('network_acl_rule')->middleware('throttle:30,1')->name('api.v1.network-acl-rules.destroy');
    // Public IPs and their firewall rules (docs/NETWORKING.md, N2).
    Route::get('/networks/{network}/public-ips', [PublicIpController::class, 'index'])->whereUuid('network')->name('api.v1.networks.public-ips.index');
    Route::post('/networks/{network}/public-ips', [PublicIpController::class, 'store'])->whereUuid('network')->middleware(['billing.ready', 'throttle:20,1'])->name('api.v1.networks.public-ips.store');
    Route::get('/public-ips', [PublicIpController::class, 'all'])->name('api.v1.public-ips.index');
    Route::get('/vpcs/{vpc}/public-ips', [PublicIpController::class, 'ofVpc'])->whereUuid('vpc')->name('api.v1.vpcs.public-ips.index');
    Route::post('/public-ips/{public_ip}/static-nat', [PublicIpController::class, 'enableStaticNat'])->whereUuid('public_ip')->middleware('throttle:30,1')->name('api.v1.public-ips.static-nat.store');
    Route::delete('/public-ips/{public_ip}/static-nat', [PublicIpController::class, 'disableStaticNat'])->whereUuid('public_ip')->middleware('throttle:30,1')->name('api.v1.public-ips.static-nat.destroy');
    Route::get('/public-ips/{public_ip}', [PublicIpController::class, 'show'])->whereUuid('public_ip')->name('api.v1.public-ips.show');
    Route::delete('/public-ips/{public_ip}', [PublicIpController::class, 'destroy'])->whereUuid('public_ip')->middleware('throttle:30,1')->name('api.v1.public-ips.destroy');
    Route::post('/public-ips/{public_ip}/port-forwarding-rules', [PublicIpController::class, 'storeForward'])->whereUuid('public_ip')->middleware('throttle:30,1')->name('api.v1.public-ips.port-forwarding-rules.store');
    Route::post('/public-ips/{public_ip}/load-balancers', [PublicIpController::class, 'storeBalancer'])->whereUuid('public_ip')->middleware('throttle:30,1')->name('api.v1.public-ips.load-balancers.store');
    Route::patch('/load-balancers/{load_balancer}', [PublicIpController::class, 'updateBalancer'])->whereUuid('load_balancer')->middleware('throttle:30,1')->name('api.v1.load-balancers.update');
    Route::delete('/load-balancers/{load_balancer}', [PublicIpController::class, 'destroyBalancer'])->whereUuid('load_balancer')->middleware('throttle:30,1')->name('api.v1.load-balancers.destroy');
    Route::put('/load-balancers/{load_balancer}/stickiness', [PublicIpController::class, 'stickiness'])->whereUuid('load_balancer')->middleware('throttle:30,1')->name('api.v1.load-balancers.stickiness.update');
    Route::post('/load-balancers/{load_balancer}/machines', [PublicIpController::class, 'addBalancedMachine'])->whereUuid('load_balancer')->middleware('throttle:30,1')->name('api.v1.load-balancers.machines.store');
    Route::delete('/load-balancers/{load_balancer}/machines/{virtual_machine}', [PublicIpController::class, 'removeBalancedMachine'])->whereUuid(['load_balancer', 'virtual_machine'])->middleware('throttle:30,1')->name('api.v1.load-balancers.machines.destroy');
    Route::patch('/port-forwarding-rules/{port_forwarding_rule}', [PublicIpController::class, 'updateForward'])->whereUuid('port_forwarding_rule')->middleware('throttle:30,1')->name('api.v1.port-forwarding-rules.update');
    Route::delete('/port-forwarding-rules/{port_forwarding_rule}', [PublicIpController::class, 'destroyForward'])->whereUuid('port_forwarding_rule')->middleware('throttle:30,1')->name('api.v1.port-forwarding-rules.destroy');
    Route::post('/public-ips/{public_ip}/firewall-rules', [PublicIpController::class, 'storeRule'])->whereUuid('public_ip')->middleware('throttle:30,1')->name('api.v1.public-ips.firewall-rules.store');
    Route::delete('/firewall-rules/{firewall_rule}', [PublicIpController::class, 'destroyRule'])->whereUuid('firewall_rule')->middleware('throttle:30,1')->name('api.v1.firewall-rules.destroy');
    Route::post('/vpcs/{vpc}/tiers', [VpcController::class, 'storeTier'])->whereUuid('vpc')->middleware(['billing.ready', 'throttle:30,1'])->name('api.v1.vpcs.tiers.store');
});
