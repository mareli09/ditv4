<?php

/*
| Text of Informed Consent 5 – Online Feedback (Informed Consent Forms, pilot study). Edit here when the
| ethics committee approves a revised wording. Both checkboxes are always unchecked by default; feedback is
| accepted either way, and only feedback with BOTH boxes ticked is used for research (CLAUDE.md rule 9).
| The institution's name is deliberately not shown on the form (rule 10).
*/

return [
    'consent' => [
        'heading' => 'About this feedback form.',
        'about' => 'Your feedback helps the organizing institution improve its outreach activities. With your permission, it may also be used, without your name, in a doctoral study on outreach decision support (“4CESO: A Web-Based Decision Support System for University Outreach Programs,” Jenelyn M. Aranas, Angeles University Foundation).',
        'no_personal' => 'Do not write your name, phone number or other personal details in your comment.',
        'optional' => 'Using your feedback for research is optional. You may still submit feedback without agreeing. Research data are protected under the Data Privacy Act of 2012 and reported only in group form.',
        'questions' => 'Questions: aranas.jenelyn@auf.edu.ph.',
        'age' => 'I am 18 years old or older.',
        'research' => 'I agree that my feedback may be used, without my name, for this research.',
        'short' => 'Feedback is anonymous. Research use is optional, for adults (18+) only, and needs your consent on the form.',
    ],

    'form' => [
        'title' => 'Activity feedback',
        'rating' => 'How would you rate this activity?',
        'rating_labels' => [1 => 'Very poor', 2 => 'Poor', 3 => 'Fair', 4 => 'Good', 5 => 'Very good'],
        'comment' => 'Comments or suggestions (optional)',
        'comment_help' => 'Up to 2,000 characters.',
        'submit' => 'Submit feedback',
        'thanks_title' => 'Thank you!',
        'thanks' => 'Your feedback has been recorded. You may now close this page.',
        'unavailable_title' => 'Feedback form not available',
        'unavailable' => 'This feedback link is not open. It may have expired, or the link may be incomplete. Please ask the activity organizers for help.',
        'not_yet' => 'This feedback form opens on the day of the activity.',
    ],

    'poster' => [
        'heading' => 'Tell us how the activity went',
        'scan' => 'Scan the QR code with your phone camera, or open this link:',
        'no_login' => 'No account or login needed. It takes about 2 minutes.',
    ],
];
