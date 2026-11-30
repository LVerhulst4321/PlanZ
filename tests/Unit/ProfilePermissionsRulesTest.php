<?php

use PHPUnit\Framework\TestCase;

// Which "Permissions" questions on My Profile must be answered (REQUIRE_PROFILE_PERMISSIONS),
// and which of them a participant hasn't answered, before and after a save.
final class ProfilePermissionsRulesTest extends TestCase
{
    private const ALL = ['interested', 'share_email', 'use_photo', 'allow_streaming', 'allow_recording'];

    private function settings(array $overrides = []): array
    {
        return array_merge([
            'REQUIRE_PROFILE_PERMISSIONS' => true,
            'ENABLE_SHARE_EMAIL_QUESTION' => true,
            'ENABLE_USE_PHOTO_QUESTION' => true,
            'ENABLE_ALLOW_STREAMING_QUESTION' => true,
            'ENABLE_ALLOW_RECORDING_QUESTION' => true,
        ], $overrides);
    }

    public function testNothingIsRequiredWhenTheSettingIsOff(): void
    {
        $this->assertSame([], profile_required_permissions($this->settings(['REQUIRE_PROFILE_PERMISSIONS' => false])));
    }

    public function testEveryShownQuestionIsRequired(): void
    {
        $this->assertSame(self::ALL, profile_required_permissions($this->settings()));
    }

    public function testQuestionsThatAreSwitchedOffAreNotRequired(): void
    {
        $required = profile_required_permissions($this->settings([
            'ENABLE_SHARE_EMAIL_QUESTION' => false,
            'ENABLE_ALLOW_RECORDING_QUESTION' => false,
        ]));
        $this->assertSame(['interested', 'use_photo', 'allow_streaming'], $required);
    }

    public function testTheInterestedQuestionHasNoSwitchSoIsAlwaysRequired(): void
    {
        $required = profile_required_permissions($this->settings([
            'ENABLE_SHARE_EMAIL_QUESTION' => false,
            'ENABLE_USE_PHOTO_QUESTION' => false,
            'ENABLE_ALLOW_STREAMING_QUESTION' => false,
            'ENABLE_ALLOW_RECORDING_QUESTION' => false,
        ]));
        $this->assertSame(['interested'], $required);
    }

    public static function answers(): array
    {
        return [
            'yes' => [1, true],
            'no' => [2, true],
            'yes as a string from the database or a form' => ['1', true],
            'no as a string' => ['2', true],
            'null (never answered)' => [null, false],
            'zero (blank "interested" option)' => [0, false],
            'blank option value "0"' => ['0', false],
            'blank option value "null"' => ['null', false],
            'empty string' => ['', false],
            'anything else' => ['3', false],
        ];
    }

    /** @dataProvider answers */
    public function testOnlyYesAndNoCountAsAnswers($value, bool $answered): void
    {
        $this->assertSame($answered, profile_permission_is_answered($value));
    }

    public function testUnansweredQuestionsAreListed(): void
    {
        $values = ['interested' => 1, 'share_email' => 1, 'use_photo' => null, 'allow_streaming' => 2, 'allow_recording' => 0];
        $this->assertSame(['use_photo', 'allow_recording'], profile_unanswered_permissions($values, self::ALL));
    }

    public function testUnansweredQuestionsThatArentRequiredAreIgnored(): void
    {
        $values = ['interested' => 1, 'share_email' => null];
        $this->assertSame([], profile_unanswered_permissions($values, ['interested']));
    }

    public function testAMissingColumnCountsAsUnanswered(): void
    {
        $this->assertSame(['use_photo'], profile_unanswered_permissions(['interested' => 1], ['interested', 'use_photo']));
    }

    public function testASaveOnlyChangesTheQuestionsItPosts(): void
    {
        // My Profile only posts the fields that changed.
        $current = ['interested' => 1, 'share_email' => 1, 'use_photo' => null, 'allow_streaming' => 2, 'allow_recording' => 1];
        $after = profile_permissions_after_update($current, ['use_photo' => '2', 'bio' => 'unrelated']);
        $this->assertSame(['interested' => 1, 'share_email' => 1, 'use_photo' => '2', 'allow_streaming' => 2, 'allow_recording' => 1], $after);
        $this->assertSame([], profile_unanswered_permissions($after, self::ALL));
    }

    public function testASaveCantChangeAnAnswerBackToBlank(): void
    {
        $current = array_fill_keys(self::ALL, 1);
        $after = profile_permissions_after_update($current, ['share_email' => '0']);
        $this->assertSame(['share_email'], profile_unanswered_permissions($after, self::ALL));
    }

    public function testASaveThatLeavesAQuestionUnansweredIsStillIncomplete(): void
    {
        $current = array_merge(array_fill_keys(self::ALL, 1), ['allow_recording' => null]);
        $after = profile_permissions_after_update($current, ['interested' => '2']);
        $this->assertSame(['allow_recording'], profile_unanswered_permissions($after, self::ALL));
    }
}
