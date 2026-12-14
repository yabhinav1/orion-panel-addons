<?php

// Settings of the Orion Subdomains add-on. After a change run
//   sudo sh /srv/pterodactyl/orion-subdomains-src/install-on-orion.sh
//
// The domain itself, the address the names point to and the Cloudflare key are NOT here: they
// are in /srv/pterodactyl/var/orion-subdomains.json on orion. Without that file the page only
// says "not switched on yet".

return [
    // shortest and longest name a member may pick (the part before the first dot)
    'min_length' => 3,
    'max_length' => 24,

    // how often one server may set or change its name per day
    'changes_per_day' => 3,

    // names nobody may take
    'blocked_names' => [
        'www', 'web', 'site', 'home', 'panel', 'orion', 'annie', 'api', 'app', 'status', 'mail', 'email', 'smtp',
        'imap', 'pop', 'mx', 'ns', 'ns1', 'ns2', 'dns', 'ftp', 'sftp', 'ssh', 'vpn', 'cdn', 'img', 'static', 'assets',
        'admin', 'administrator', 'root', 'owner', 'staff', 'mod', 'moderator', 'support', 'help', 'helpdesk',
        'login', 'signin', 'signup', 'register', 'account', 'accounts', 'auth', 'sso', 'secure', 'security', 'verify',
        'billing', 'pay', 'payment', 'payments', 'shop', 'store', 'free', 'gift', 'nitro', 'test', 'dev', 'staging',
        'localhost', 'server', 'play', 'mc', 'minecraft', 'node', 'db', 'database', 'mysql', 'git', 'docs', 'blog',
    ],

    // a name that CONTAINS one of these is refused too (look-alikes of big names, used for scams)
    'blocked_words' => [
        'paypal', 'discord', 'steam', 'google', 'gmail', 'microsoft', 'mojang', 'xbox', 'apple',
        'icloud', 'amazon', 'netflix', 'facebook', 'instagram', 'whatsapp', 'telegram', 'tiktok', 'twitter',
        'roblox', 'epicgames', 'riot', 'valorant', 'binance', 'coinbase', 'metamask', 'wallet', 'bank', 'login',
        'verify', 'support', 'admin', 'nitro', 'giveaway', 'airdrop', 'annie', 'orion', 'oracle', 'cloudflare',
    ],

    // A member's own domain may not be one of these (or anything under them).
    'reserved_domains' => ['annie.monster', 'annie.dpdns.org'],
];
