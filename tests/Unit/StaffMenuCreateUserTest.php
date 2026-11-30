<?php

use PHPUnit\Framework\TestCase;

// The staff menus' Create User item: shown only to staff with the CreateUser permission, and
// never when USE_REG_SYSTEM is on (StaffHeader.php passes adduser = 0), because users then come
// from the registration system. Renders the real menu stylesheets, both Bootstrap 4 and older.
final class StaffMenuCreateUserTest extends TestCase
{
    /** @param string[] $permissions */
    private function renderMenu(string $stylesheet, array $permissions, ?string $adduser): string
    {
        $xml = new DOMDocument('1.0', 'UTF-8');
        $query = $xml->appendChild($xml->createElement('doc'))->appendChild($xml->createElement('query'));
        $query->setAttribute('queryname', 'permission_set');
        foreach ($permissions as $permission) {
            $query->appendChild($xml->createElement('row'))->setAttribute('permatomtag', $permission);
        }

        $xsl = new DOMDocument();
        $this->assertTrue($xsl->load(PLANZ_ROOT . "/xsl/$stylesheet"));
        $processor = new XSLTProcessor();
        $processor->importStylesheet($xsl);
        $processor->setParameter('', 'basepath', '/');
        if ($adduser !== null) {
            $processor->setParameter('', 'adduser', $adduser);
        }
        return $processor->transformToDoc($xml)->saveHTML();
    }

    public static function menus(): array
    {
        return ['Bootstrap 4 menu' => ['StaffMenu_BS4.xsl'], 'older menu' => ['StaffMenu.xsl']];
    }

    /** @dataProvider menus */
    public function testShownToStaffWhoMayCreateUsers(string $stylesheet): void
    {
        $menu = $this->renderMenu($stylesheet, ['Staff', 'CreateUser'], '1');
        $this->assertStringContainsString('href="/AddUser.php"', $menu);
    }

    /** @dataProvider menus */
    public function testHiddenWhenUsersComeFromTheRegistrationSystem(string $stylesheet): void
    {
        $menu = $this->renderMenu($stylesheet, ['Staff', 'CreateUser'], '0');
        $this->assertStringNotContainsString('AddUser.php', $menu);
        $this->assertStringContainsString('href="/StaffPage.php"', $menu, 'the rest of the menu is still there');
    }

    /** @dataProvider menus */
    public function testHiddenWithoutTheCreateUserPermission(string $stylesheet): void
    {
        $menu = $this->renderMenu($stylesheet, ['Staff'], '1');
        $this->assertStringNotContainsString('AddUser.php', $menu);
    }

    /** @dataProvider menus */
    public function testShownAsBeforeIfNothingSaysOtherwise(string $stylesheet): void
    {
        // Anything rendering a menu without passing adduser keeps the old behaviour.
        $menu = $this->renderMenu($stylesheet, ['Staff', 'CreateUser'], null);
        $this->assertStringContainsString('href="/AddUser.php"', $menu);
    }
}
