<?php

use PHPUnit\Framework\TestCase;

// End-to-end coverage for My Suggestions and SHOW_SUGGESTED_GUESTS. Runs against the live app
// (DDEV locally, PHP's built-in server in CI). Tests for the setting's other value are skipped;
// the CI workflow turns the question off.
final class MySuggestionsTest extends TestCase
{
    private HttpClient $client;

    protected function setUp(): void
    {
        $this->deleteSuggestions(); // ParticipantSuggestions refers to the fixture participant
        TestDb::resetFixture();
        // Writing suggestions is only allowed in the 'Suggestions' phase (6), which isn't current
        // in a fresh install.
        mysqli_query(TestDb::connection(), "UPDATE Phases SET current = 1 WHERE phaseid = 6");
        $this->client = new HttpClient();
        $this->client->login(PLANZ_TEST_EMAIL, PLANZ_TEST_PASSWORD);
    }

    protected function tearDown(): void
    {
        $this->deleteSuggestions();
        TestDb::dropFixture();
    }

    private function deleteSuggestions(): void
    {
        mysqli_query(TestDb::connection(), "DELETE FROM ParticipantSuggestions WHERE badgeid = '" . PLANZ_TEST_BADGEID . "'");
    }

    private function createSuggestions(string $paneltopics, string $otherideas, string $suggestedguests): void
    {
        $db = TestDb::connection();
        mysqli_query($db, sprintf("INSERT INTO ParticipantSuggestions (badgeid, paneltopics, otherideas, suggestedguests) VALUES ('%s', '%s', '%s', '%s')",
            PLANZ_TEST_BADGEID, mysqli_real_escape_string($db, $paneltopics), mysqli_real_escape_string($db, $otherideas),
            mysqli_real_escape_string($db, $suggestedguests)));
    }

    private function suggestions(): ?array
    {
        $result = mysqli_query(TestDb::connection(), "SELECT paneltopics, otherideas, suggestedguests FROM ParticipantSuggestions WHERE badgeid = '"
            . PLANZ_TEST_BADGEID . "'");
        return mysqli_fetch_assoc($result) ?: null;
    }

    /** @param array<string,string> $fields */
    private function save(array $fields): string
    {
        $response = $this->client->post('/SubmitMySuggestions.php', $fields);
        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('Database updated successfully', $response['body']);
        return $response['body'];
    }

    private function requireGuestsQuestion(bool $shown): void
    {
        if (is_suggested_guests_shown() !== $shown) {
            $this->markTestSkipped('Needs SHOW_SUGGESTED_GUESTS set to ' . ($shown ? 'TRUE' : 'FALSE') . ' in db_name.php.');
        }
    }

    public function testShownQuestionIsOnThePageAndSaves(): void
    {
        $this->requireGuestsQuestion(true);
        $this->createSuggestions('Old topics', 'Old ideas', 'Old guests');
        $this->assertStringContainsString('name="suggestedguests"', $this->client->get('/my_suggestions.php')['body']);

        $this->save(['paneltopics' => 'New topics', 'otherideas' => 'New ideas', 'suggestedguests' => 'New guests']);

        $this->assertSame(['paneltopics' => 'New topics', 'otherideas' => 'New ideas', 'suggestedguests' => 'New guests'], $this->suggestions());
    }

    public function testHiddenQuestionIsNotOnThePage(): void
    {
        $this->requireGuestsQuestion(false);
        $this->createSuggestions('Old topics', 'Old ideas', 'Old guests');

        $page = $this->client->get('/my_suggestions.php')['body'];

        $this->assertStringContainsString('name="paneltopics"', $page);
        $this->assertStringNotContainsString('name="suggestedguests"', $page);
        $this->assertStringNotContainsString('Old guests', $page, 'hidden suggestions must not be sent to the browser');
    }

    public function testSavingWithTheQuestionHiddenKeepsEarlierGuestSuggestions(): void
    {
        $this->requireGuestsQuestion(false);
        $this->createSuggestions('Old topics', 'Old ideas', 'Old guests');

        // A request that still sends the field (an old form, or a crafted request) is ignored for it.
        $body = $this->save(['paneltopics' => 'New topics', 'otherideas' => 'New ideas', 'suggestedguests' => 'Replaced guests']);

        $this->assertSame(['paneltopics' => 'New topics', 'otherideas' => 'New ideas', 'suggestedguests' => 'Old guests'], $this->suggestions());
        $this->assertStringNotContainsString('name="suggestedguests"', $body, 'the page shown after saving hides it too');
    }

    public function testFirstSaveWithTheQuestionHiddenWorks(): void
    {
        $this->requireGuestsQuestion(false);

        $this->save(['paneltopics' => 'Topics', 'otherideas' => 'Ideas']);

        $this->assertSame(['paneltopics' => 'Topics', 'otherideas' => 'Ideas', 'suggestedguests' => ''], $this->suggestions());
    }

    public function testOverlongGuestSuggestionsAreIgnoredWhenHidden(): void
    {
        $this->requireGuestsQuestion(false);

        // The length check only applies to the question when it's shown.
        $this->save(['paneltopics' => 'Topics', 'otherideas' => 'Ideas', 'suggestedguests' => str_repeat('x', 10001)]);

        $this->assertSame('', $this->suggestions()['suggestedguests']);
    }
}
