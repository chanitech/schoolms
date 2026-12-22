<?php

/*
 * The phone menu (resources/views/partials/mobile-menu.blade.php): on screens
 * narrower than a tablet the sidebar is replaced by a button bar at the
 * bottom (Home, up to three shortcuts, Menu) and a full-screen grid of large
 * buttons built from the sidebar's own items, so each person only sees what
 * their permissions allow.
 */
return [
    // Shortcuts for the button bar, in order of preference. A shortcut shows
    // only when the person's own menu has that page; the first three found
    // are used. Labels are kept short: five buttons share a phone's width.
    'shortcuts' => [
        // Parents
        ['route' => 'guardian.fees', 'label' => 'Fees'],
        // Finance office
        ['route' => 'finance.payments.review', 'label' => 'Verify'],
        ['route' => 'finance.payments.index', 'label' => 'Payments'],
        ['route' => 'finance.student_bills.index', 'label' => 'Bills'],
        ['route' => 'finance.pocket.requests.index', 'label' => 'Pocket'],
        // Teachers
        ['route' => 'timetables.my-sessions', 'label' => 'Sessions'],
        ['route' => 'daily-reports.index', 'label' => 'Reports'],
        ['url' => 'marks', 'label' => 'Marks'],
        ['url' => 'student-attendance', 'label' => 'Attendance'],
        // Everyone
        ['route' => 'notices.index', 'label' => 'Notices'],
        ['route' => 'guardian.suggestions.index', 'label' => 'Suggestions'],
        ['url' => 'suggestions', 'label' => 'Suggestions'],
    ],

    // Show a search box above the buttons when the menu has more links than this.
    'search_from' => 12,
];
