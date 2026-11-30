<?php
// Copyright (c) 2026 PlanZ contributors. All rights reserved. See copyright document for more details.
//
// Required "Permissions" questions on My Profile (REQUIRE_PROFILE_PERMISSIONS).
//
// Each question is a column in Participants, answered 1 (Yes) or 2 (No). Anything else (null,
// 0, or the blank option's "null") means unanswered. A question is only required while it is
// shown, so a question switched off with its ENABLE_..._QUESTION setting never is.

// Participants column => the setting that shows the question, or null if it's always shown.
const PROFILE_PERMISSION_QUESTIONS = [
    'interested' => null,
    'share_email' => 'ENABLE_SHARE_EMAIL_QUESTION',
    'use_photo' => 'ENABLE_USE_PHOTO_QUESTION',
    'allow_streaming' => 'ENABLE_ALLOW_STREAMING_QUESTION',
    'allow_recording' => 'ENABLE_ALLOW_RECORDING_QUESTION',
];

// The settings that decide which questions are required, read from db_name.php. Tests pass
// their own array to the functions below instead.
function profile_permissions_settings(): array {
    $settings = ['REQUIRE_PROFILE_PERMISSIONS' => defined('REQUIRE_PROFILE_PERMISSIONS') && REQUIRE_PROFILE_PERMISSIONS === true];
    foreach (PROFILE_PERMISSION_QUESTIONS as $setting) {
        if ($setting !== null) {
            $settings[$setting] = defined($setting) && constant($setting) === true;
        }
    }
    return $settings;
}

// The columns of the questions a participant must answer: none unless REQUIRE_PROFILE_PERMISSIONS
// is on, and then every question that is shown.
function profile_required_permissions(?array $settings = null): array {
    $settings = $settings ?? profile_permissions_settings();
    if (empty($settings['REQUIRE_PROFILE_PERMISSIONS'])) {
        return [];
    }
    $required = [];
    foreach (PROFILE_PERMISSION_QUESTIONS as $column => $setting) {
        if ($setting === null || !empty($settings[$setting])) {
            $required[] = $column;
        }
    }
    return $required;
}

function profile_permission_is_answered($value): bool {
    return in_array((string)$value, ['1', '2'], true);
}

// Which of the required questions are unanswered in $values (a Participants row, or a row with
// a profile update applied; see profile_permissions_after_update()).
function profile_unanswered_permissions(array $values, array $required): array {
    return array_values(array_filter($required, fn($column) => !profile_permission_is_answered($values[$column] ?? null)));
}

// A participant's answers as they would be after saving $posted (My Profile only posts the
// fields that changed) over their current $values.
function profile_permissions_after_update(array $values, array $posted): array {
    foreach (array_keys(PROFILE_PERMISSION_QUESTIONS) as $column) {
        if (array_key_exists($column, $posted)) {
            $values[$column] = $posted[$column];
        }
    }
    return $values;
}

// A participant's unanswered required questions, read from the database, as they would be after
// saving $posted. Returns an empty array, without a query, when REQUIRE_PROFILE_PERMISSIONS is off.
function profile_unanswered_permissions_for($badgeid, array $posted = []): array {
    $required = profile_required_permissions();
    if (count($required) === 0 || $badgeid === null || $badgeid === '') {
        return [];
    }
    // Only the required columns: allow_streaming and allow_recording come from a later upgrade
    // (99ZED), so a site that hasn't run it, and doesn't ask those questions, mustn't need them.
    $columns = implode(', ', $required);
    $result = mysqli_query_with_prepare_and_exit_on_error("SELECT $columns FROM Participants WHERE badgeid = ?;", 's', [$badgeid]);
    $row = $result ? mysqli_fetch_assoc($result) : null;
    if ($result) {
        mysqli_free_result($result);
    }
    return $row ? profile_unanswered_permissions(profile_permissions_after_update($row, $posted), $required) : [];
}
