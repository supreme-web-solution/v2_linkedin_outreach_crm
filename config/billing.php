<?php

return [

    'require_entitlement' => env('BILLING_REQUIRE_ENTITLEMENT', true),

    'jvzoo_secret' => env('JVZOO_SECRET'),

    'platform_admin_emails' => array_filter(array_map(
        'trim',
        explode(',', env('PLATFORM_ADMIN_EMAILS', ''))
    )),

    'entitlements' => [
        'FE',
        'Bundle',
        'Reseller',
        'AffiliateCampaignVault',
        'ProfitMultiplier',
        'AiCalling', // add-on: AI Calling (also included in Bundle)
        'WhiteLabel', // the white label tool: sold with the enterprise product, or switched on by an admin
        'WhiteLabelLicense',
        'AffiliateOffers',
        'FeatureRequest',
        'VipSession',
        'BlueprintVault',
        'DfyAgencyAccelerator',
    ],

    'bundles' => [
        'fe' => ['FE'],
        'reseller' => ['FE', 'Reseller'],
        'full' => ['FE', 'Bundle', 'Reseller', 'AffiliateCampaignVault', 'ProfitMultiplier'], // older full access; not sold
        'enterprise' => ['FE', 'Reseller', 'WhiteLabel', 'WhiteLabelLicense', 'AffiliateOffers', 'FeatureRequest', 'VipSession', 'BlueprintVault'],
    ],

    /*
     * Upgrade pages sold on JVZoo. Each key is also the entitlement that unlocks the page, and
     * 'component' is the file in resources/js/pages/upgrades. No other licence includes them.
     */
    'upgrade_pages' => [
        'WhiteLabelLicense' => ['title' => 'White-Label Enterprise License', 'slug' => 'white-label-license', 'component' => 'WhiteLabelLicense'],
        'AffiliateOffers' => ['title' => '30 Proven Affiliate Offers', 'slug' => 'affiliate-offers', 'component' => 'AffiliateOffers'],
        'FeatureRequest' => ['title' => 'New Feature Request Privilege', 'slug' => 'feature-requests', 'component' => 'FeatureRequest'],
        'VipSession' => ['title' => 'VIP Campaign Activation Session', 'slug' => 'vip-activation-session', 'component' => 'VipSession'],
        'BlueprintVault' => ['title' => 'Campaign Blueprint Vault', 'slug' => 'campaign-blueprint-vault', 'component' => 'BlueprintVault'],
        'DfyAgencyAccelerator' => ['title' => 'DFY Agency Accelerator', 'slug' => 'dfy-agency-accelerator', 'component' => 'DfyAgencyAccelerator'],
    ],

    /*
     * JVZoo product IDs (cproditem) and the entitlements each purchase grants.
     * Synced into v2_products by ProductSeeder; IDs not listed here are removed.
     */
    'jvzoo_products' => [
        ['product_id' => '466053', 'name' => 'FE', 'bundle' => 'fe'],
        ['product_id' => '466059', 'name' => 'FE + Reseller', 'bundle' => 'reseller'],
        ['product_id' => '467205', 'name' => 'Enterprise', 'bundle' => 'enterprise'],
        ['product_id' => '467187', 'name' => 'Reseller', 'entitlements' => ['Reseller']],
        ['product_id' => '467189', 'name' => 'Reseller', 'entitlements' => ['Reseller']],
        ['product_id' => '467211', 'name' => 'DFY Agency Accelerator', 'entitlements' => ['DfyAgencyAccelerator']],
    ],

];
