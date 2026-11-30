<?php
// Clinic details shown on students' Home. Change the values below; nothing else needs editing.
// TODO: confirm the room number and the hours with the University Clinic.

return [
    'name'       => 'University Clinic',
    'location'   => 'NEU campus. Room to be confirmed.',            // TODO: put the real room, e.g. "Room 105, Main Building"
    'hours_text' => 'Monday to Friday, 8:00 AM to 5:00 PM',         // TODO: confirm

    // Used for the "Open now" badge. Days: 1 = Monday ... 7 = Sunday. Times in 24-hour format.
    'open_days'  => [1, 2, 3, 4, 5],
    'open_time'  => '08:00',
    'close_time' => '17:00',

    // What to bring
    'bring'      => [
        'Your Chest X-Ray result',
        'Your Physical Examination form',
    ],
    'note'       => '',   // optional extra line, for example "Bring a valid school ID."
];