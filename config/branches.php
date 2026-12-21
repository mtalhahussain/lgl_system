<?php

/*
 * Multi-branch (U170–U177). The first branch is created automatically when the
 * branches migration runs (or by BranchSeeder) and every existing record is
 * mapped to it. Admin adds further branches in Admin > Branches.
 */
return [
    'default' => [
        'name' => 'NIPA',
        'code' => 'NIPA', // prefixes new receipt/voucher numbers, e.g. NIPA-LGL-…
        'address' => 'FL 4/16, 2nd Floor, Block 5, Rashid Minhas Road, Gulshan-e-Iqbal, Karachi, Pakistan',
        'phone' => '+923240229441',
        'email' => 'landofgermanlanguage@gmail.com',
    ],
];
