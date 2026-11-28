<?php
return [
 'start'=>env('CAMPAIGN_START','2026-12-01T00:00:00-03:00'),
 'end'=>env('CAMPAIGN_END','2027-01-07T00:00:00-03:00'),
 'game_token'=>env('GAME_TOKEN'), 'client_id'=>env('LIVEPIX_CLIENT_ID'),
 'client_secret'=>env('LIVEPIX_CLIENT_SECRET'), 'scope'=>env('LIVEPIX_SCOPE','account:read messages:read webhooks'),
 'user_id'=>env('LIVEPIX_USER_ID'), 'webhook_secret'=>env('LIVEPIX_WEBHOOK_SECRET'),
 'livepix_auto_publish'=>env('LIVEPIX_AUTO_PUBLISH',false),
 'url'=>'https://livepix.gg/eufelipemateus',
 'tiers'=>[1500=>1,2500=>2,5000=>3,10000=>4,15000=>5,25000=>6,50000=>7],
];
