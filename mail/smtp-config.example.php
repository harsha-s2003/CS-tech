<?php
// EXAMPLE - no real password. On a new server (or PC): copy this file to mail/smtp-config.php in the same
// folder and put the real SMTP password in it. smtp-config.php is ignored by git and blocked from the browser.
//
// Email (SMTP) settings only. The Google Sheet settings stay in mail/mail-config.php.
// Without mail/smtp-config.php the form still saves to the Google Sheet; it just sends no email.

return [
    'send_email'    => true,
    'smtp_servers'  => ['tls://smtp.rediffmailpro.com:587'],   // tls:// = STARTTLS on port 587
    'smtp_auth'     => true,
    'smtp_username' => 'contactus@cstech.ai',
    'smtp_password' => 'CHANGE-ME',                            // the real password goes only in smtp-config.php

    'from_email' => 'contactus@cstech.ai',
    'from_name'  => 'Geospatial Americas',
    'to'  => ['cstechaigeospatialamericas@gmail.com' => 'Geospatial Americas Leads'],
    'bcc' => ['yogesh@convomax.com' => 'Geospatial Americas Leads'],

    // %s = the visitor's name (ticket: subject, then name)
    'subject_enquiry' => 'Geospatial Americas lead from %s',
    'subject_ticket'  => 'Support ticket "%s" from %s',
];
