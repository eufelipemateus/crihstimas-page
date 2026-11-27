<?php
return [
 'start'=>env('CAMPAIGN_START','2026-12-01T00:00:00-03:00'),
 'end'=>env('CAMPAIGN_END','2027-01-07T00:00:00-03:00'),
 'admin_token'=>env('CAMPAIGN_ADMIN_TOKEN'),
 'game_token'=>env('GAME_TOKEN'), 'client_id'=>env('LIVEPIX_CLIENT_ID'),
 'client_secret'=>env('LIVEPIX_CLIENT_SECRET'), 'scope'=>env('LIVEPIX_SCOPE'),
 'user_id'=>env('LIVEPIX_USER_ID'), 'webhook_secret'=>env('LIVEPIX_WEBHOOK_SECRET'),
 'url'=>'https://livepix.gg/eufelipemateus',
 'tiers'=>[1500=>1,2500=>2,5000=>3,10000=>4,15000=>5,25000=>6,50000=>7],
];
