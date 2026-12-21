<?php
return [
    'enabled' => env('SUPPORT_TRIAGE_ENABLED', false),
    'thread_suggestions' => (bool) env('SUPPORT_MAIL_THREAD_SUGGESTIONS', false),
    'vita_actor_id' => (int) env('SUPPORT_TRIAGE_VITA_ID', 0),
    'mailbox' => env('SUPPORT_TRIAGE_MAILBOX_ID', ''),
    'push_key' => env('SUPPORT_TRIAGE_PUSH_KEY', ''),
    'pilot_subject' => env('SUPPORT_TRIAGE_PILOT_SUBJECT', ''),
];
