<?php

use PHPUnit\Framework\TestCase;

// End-to-end coverage for Create User (AddUser.php) and USE_REG_SYSTEM. Runs against the live app
// (DDEV locally, PHP's built-in server in CI) as a staff user. Tests for the setting's other value
// are skipped.
final class StaffCreateUserTest extends TestCase
{
    private const NEW_USER_EMAIL = 'planz-test-created-user@example.invalid';

    private HttpClient $client;

    protected function setUp(): void
    {
        $this->deleteCreatedUser();
        TestDb::resetFixture();
        // Administrator (role 1) has Staff, CreateUser and EditUserPermRoles in every phase.
        mysqli_query(TestDb::connection(), "INSERT INTO UserHasPermissionRole (badgeid, permroleid) VALUES ('" . PLANZ_TEST_BADGEID . "', 1)");
        $this->client = new HttpClient();
        $this->client->login(PLANZ_TEST_EMAIL, PLANZ_TEST_PASSWORD);
    }

    protected function tearDown(): void
    {
        $this->deleteCreatedUser();
        TestDb::dropFixture();
    }

    // Removes any user a test created through the form, wherever its badge ID came from.
    private function deleteCreatedUser(): void
    {
        $db = TestDb::connection();
        $result = mysqli_query($db, "SELECT badgeid FROM CongoDump WHERE email = '" . self::NEW_USER_EMAIL . "'");
        foreach (mysqli_fetch_all($result, MYSQLI_ASSOC) as $row) {
            $badgeid = mysqli_real_escape_string($db, $row['badgeid']);
            foreach (['UserHasPermissionRole', 'CongoDumpHistory', 'CongoDump', 'Participants'] as $table) {
                mysqli_query($db, "DELETE FROM `$table` WHERE badgeid = '$badgeid'");
            }
        }
    }

    private function createdUserCount(): int
    {
        $result = mysqli_query(TestDb::connection(), "SELECT COUNT(*) AS n FROM CongoDump WHERE email = '" . self::NEW_USER_EMAIL . "'");
        return (int)mysqli_fetch_assoc($result)['n'];
    }

    private function requireRegSystem(bool $on): void
    {
        if ((USE_REG_SYSTEM === true) !== $on) {
            $this->markTestSkipped('Needs USE_REG_SYSTEM set to ' . ($on ? 'TRUE' : 'FALSE') . ' in db_name.php.');
        }
    }

    public function testStaffCanCreateUsersWithoutARegistrationSystem(): void
    {
        $this->requireRegSystem(false);

        $this->assertStringContainsString('AddUser.php', $this->client->get('/StaffPage.php')['body'], 'the menu offers Create User');
        $page = $this->client->get('/AddUser.php');
        $this->assertSame(200, $page['status']);
        $this->assertStringContainsString('name="PostCheck"', $page['body'], 'the Create User form is shown');
    }

    public function testCreateUserIsHiddenWhenUsersComeFromTheRegistrationSystem(): void
    {
        $this->requireRegSystem(true);

        $staffPage = $this->client->get('/StaffPage.php')['body'];
        $this->assertStringContainsString('StaffPage.php', $staffPage, 'the staff menu is shown');
        $this->assertStringNotContainsString('AddUser.php', $staffPage);
    }

    public function testCreateUserPageRefusesWhenUsersComeFromTheRegistrationSystem(): void
    {
        $this->requireRegSystem(true);

        $page = $this->client->get('/AddUser.php')['body'];

        $this->assertStringContainsString("can't be created in PlanZ", $page);
        $this->assertStringNotContainsString('name="PostCheck"', $page, 'no form is shown');
    }

    public function testNoUserIsCreatedWhenUsersComeFromTheRegistrationSystem(): void
    {
        $this->requireRegSystem(true);

        // A request straight to the page, as if the form had been submitted.
        $this->client->post('/AddUser.php', ['PostCheck' => '1', 'firstname' => 'Created', 'lastname' => 'User',
            'email' => self::NEW_USER_EMAIL, 'override' => '1']);

        $this->assertSame(0, $this->createdUserCount());
    }
}
