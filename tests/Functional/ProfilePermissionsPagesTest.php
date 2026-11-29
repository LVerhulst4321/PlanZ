<?php

use PHPUnit\Framework\TestCase;

// End-to-end coverage for REQUIRE_PROFILE_PERMISSIONS: My Profile's required "Permissions"
// questions, the server refusing saves that would leave one unanswered, and the reminder on other
// participant pages. Runs against the live app (DDEV locally, PHP's built-in server in CI), so it
// needs REQUIRE_PROFILE_PERMISSIONS and every ENABLE_..._QUESTION setting on in db_name.php; the
// CI workflow turns them on.
final class ProfilePermissionsPagesTest extends TestCase
{
    private const QUESTIONS = ['interested', 'share_email', 'use_photo', 'allow_streaming', 'allow_recording'];

    private HttpClient $client;

    protected function setUp(): void
    {
        if (profile_required_permissions() !== self::QUESTIONS) {
            $this->markTestSkipped('Needs REQUIRE_PROFILE_PERMISSIONS and every ENABLE_..._QUESTION setting set to TRUE in db_name.php.');
        }
        TestDb::resetFixture();
        $this->client = new HttpClient();
        $this->client->login(PLANZ_TEST_EMAIL, PLANZ_TEST_PASSWORD);
    }

    protected function tearDown(): void
    {
        TestDb::dropFixture();
    }

    /** @param array<string,int|null> $answers */
    private function setAnswers(array $answers): void
    {
        $answers = array_merge(array_fill_keys(self::QUESTIONS, 1), $answers);
        $set = implode(', ', array_map(fn($c, $v) => "`$c` = " . ($v === null ? 'NULL' : (int)$v), array_keys($answers), $answers));
        mysqli_query(TestDb::connection(), "UPDATE Participants SET $set WHERE badgeid = '" . PLANZ_TEST_BADGEID . "'");
    }

    private function answers(): array
    {
        $result = mysqli_query(TestDb::connection(), 'SELECT ' . implode(', ', self::QUESTIONS)
            . " FROM Participants WHERE badgeid = '" . PLANZ_TEST_BADGEID . "'");
        return array_map(fn($v) => $v === null ? null : (int)$v, mysqli_fetch_assoc($result));
    }

    /** @param array<string,string> $fields */
    private function save(array $fields): array
    {
        return $this->client->post('/SubmitMyContact.php', array_merge(['ajax_request_action' => 'update_participant'], $fields));
    }

    private function profilePage(): DOMXPath
    {
        $page = $this->client->get('/my_contact.php');
        $this->assertSame(200, $page['status']);
        $doc = new DOMDocument();
        @$doc->loadHTML($page['body']);
        return new DOMXPath($doc);
    }

    public function testAnsweringTheLastQuestionSaves(): void
    {
        $this->setAnswers(['use_photo' => null]);

        $response = $this->save(['use_photo' => '2']);

        $this->assertSame(200, $response['status'], $response['body']);
        $this->assertStringContainsString('Database updated successfully', $response['body']);
        $this->assertSame(2, $this->answers()['use_photo']);
    }

    public function testAnAnswerCantBeChangedBackToBlank(): void
    {
        $this->setAnswers([]);

        foreach (['share_email' => '0', 'allow_streaming' => 'null', 'interested' => '0'] as $question => $blank) {
            $response = $this->save([$question => $blank]);
            $this->assertSame(500, $response['status'], "$question = $blank should be refused");
            $this->assertStringContainsString('Please answer all the questions under Permissions', $response['body']);
        }
        $this->assertSame(array_fill_keys(self::QUESTIONS, 1), $this->answers(), 'nothing may be saved');
    }

    public function testNothingElseSavesWhileAQuestionIsUnanswered(): void
    {
        $this->setAnswers(['allow_recording' => null]);

        $response = $this->save(['interested' => '2']);

        $this->assertSame(500, $response['status']);
        $this->assertSame(1, $this->answers()['interested'], 'the other change must not be saved either');
        $this->assertNull($this->answers()['allow_recording']);
    }

    public function testChangingAnAnswerStillWorks(): void
    {
        $this->setAnswers([]);

        $response = $this->save(['share_email' => '2']);

        $this->assertSame(200, $response['status'], $response['body']);
        $this->assertSame(2, $this->answers()['share_email']);
    }

    public function testOtherPagesRemindParticipantsWithUnansweredQuestions(): void
    {
        $this->setAnswers(['share_email' => null]);
        $welcome = $this->client->get('/welcome.php')['body'];
        $this->assertStringContainsString('id="unansweredPermissions"', $welcome);
        $this->assertStringContainsString('my_contact.php', $welcome);

        $this->setAnswers([]);
        $this->assertStringNotContainsString('id="unansweredPermissions"', $this->client->get('/welcome.php')['body']);
    }

    public function testTheProfilePageItselfHasNoReminder(): void
    {
        $this->setAnswers(['share_email' => null]);

        $xpath = $this->profilePage();

        $this->assertSame(0, $xpath->query('//*[@id="unansweredPermissions"]')->length);
    }

    public function testOnlyUnansweredQuestionsOfferABlankOption(): void
    {
        $this->setAnswers(['use_photo' => null, 'allow_streaming' => null]);

        $xpath = $this->profilePage();

        foreach (self::QUESTIONS as $question) {
            $select = $xpath->query("//select[@id='$question']")->item(0);
            $this->assertNotNull($select, "$question is on the page");
            $this->assertSame('1', $select->getAttribute('data-required'), "$question is marked required");
            $values = array_map(fn($o) => $o->getAttribute('value'), iterator_to_array($xpath->query('option', $select)));
            $blank = array_values(array_diff($values, ['1', '2']));
            if (in_array($question, ['use_photo', 'allow_streaming'], true)) {
                $this->assertCount(1, $blank, "unanswered $question keeps its blank option");
            } else {
                $this->assertSame([], $blank, "answered $question has no blank option");
            }
        }
    }
}
