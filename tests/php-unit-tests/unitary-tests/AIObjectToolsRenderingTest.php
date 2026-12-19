<?php
/**
 * Tests for the REST-consistent rendering of non-scalar attribute values
 * (link sets, tag sets, case logs) through AIObjectTools.
 *
 * Regression coverage for #85:
 *  - link sets used to come out as '' (ormLinkSet casts to ''), which any
 *    ($value !== '') screening then discards as if it were credential-bearing;
 *  - tag sets used to come out as a ", "-joined string whose boundaries are
 *    ambiguous, and an empty set even cast to a single space.
 *
 * The rendered structures are asserted against the semantics of the core's
 * own REST/JSON export (ObjectResult::MakeResultValue): arrays of per-link
 * entries with the back-reference to the host object skipped, and arrays of
 * tag codes.
 *
 * Regression coverage for #93: the credential filter must also apply inside
 * link-set entries — a credential-bearing attribute of the linked class (or
 * an external field pointing at one) is rendered as '*****', like the core's
 * SanitizeTrait::SanitizeFieldIfSensitive() does for REST output.
 *
 * Regression coverage for #71:
 *  - case logs used to come out as the raw log text (ormCaseLog::__toString(),
 *    "==========" separators) or '' when the log was empty — the latter again
 *    indistinguishable from a withheld credential.
 *
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

namespace Itomig\iTop\AiBase\Test;

use AttributeExternalField;
use AttributeLinkedSet;
use Combodo\iTop\Test\UnitTest\ItopDataTestCase;
use Itomig\iTop\Extension\AIBase\Helper\AIObjectTools;
use MetaModel;
use ormCaseLog;
use ormTagSet;
use utils;

class AIObjectToolsRenderingTest extends ItopDataTestCase
{
	const CREATE_TEST_ORG = true;

	/**
	 * UNQUALIFIED, exactly as AIObjectTools::SENSITIVE_ATTRIBUTE_TYPES has them.
	 *
	 * The attribute classes moved namespace between iTop versions: in 3.2.x they
	 * are global (AttributePassword), in 3.3 they live in
	 * Combodo\iTop\Core\AttributeDefinition. The unqualified names resolve on
	 * both (see sources/alias.php); a fully qualified 3.3 name matches nothing
	 * on 3.2 and would make every test here skip silently.
	 */
	private const SENSITIVE_TYPES = [
		'AttributePassword',
		'AttributeEncryptedString',
		'AttributeOneWayPassword',
	];

	/**
	 * Deliberately recognisable. If this string ever turns up in a log, a prompt
	 * or a test report, it is obvious where it came from and that it is not real.
	 */
	private const PROBE = 'DUMMY-NOT-A-REAL-SECRET-c7f21a';

	protected function setUp(): void
	{
		parent::setUp();
		$this->RequireOnceItopFile('/env-production/itomig-ai-base/vendor/autoload.php');
	}

	/**
	 * The case-log format tests change a module setting in the in-memory config,
	 * which ItopDataTestCase does not restore by itself. Reset it so a test
	 * running afterwards (and under --order-by=random) sees the default again.
	 */
	protected function tearDown(): void
	{
		utils::GetConfig()->SetModuleSetting(
			'itomig-ai-base',
			AIObjectTools::SETTING_CASE_LOG_FORMAT,
			null
		);
		parent::tearDown();
	}

	/**
	 * A tag set must reach the model as the same JSON array the core REST/JSON
	 * export produces (AttributeTagSet::GetForJSON), never as a ", "-joined
	 * string; the empty set, which used to cast to a single space, has its own
	 * sibling test below (#85, Case 3).
	 *
	 * The tag codes are alphanumeric and do not collide with the standard iTop
	 * sample data: the sample data already carries a "network" tag on
	 * FAQ.domains (creating it again fails with "Tags codes or labels must be
	 * unique"), and iTop tag codes may only contain [A-Za-z0-9], start with a
	 * letter and be at most 20 characters long (Core:TagSetFieldData:ErrorTagCodeSyntax).
	 * The test was removed from #64 because of the first problem and is restored
	 * here with codes that satisfy both constraints.
	 */
	public function testTagSetRenderingIsRestConsistentJsonArray(): void
	{
		if (!MetaModel::IsValidClass('FAQ')) {
			static::markTestSkipped('FAQ class (itop-faq-light) not present in this datamodel.');
		}

		$this->CreateTagData('FAQ', 'domains', 'phpunitnet', 'Phpunit Network');
		$this->CreateTagData('FAQ', 'domains', 'phpunitprio', 'Phpunit Priority high');
		$oFaq = $this->CreateObjectWithTagSet();

		$oTags = new ormTagSet('FAQ', 'domains');
		$oTags->Add('phpunitnet');
		$oTags->Add('phpunitprio');
		$oFaq->Set('domains', $oTags);

		$oTools = new AIObjectTools();
		$oTools->setContext($oFaq);
		$sRendered = $oTools->get_attribute('domains');

		static::assertNotSame('', $sRendered,
			'An empty string means "withheld because credential-bearing" — a tag set is never that.');
		$aDecoded = json_decode($sRendered, true);
		static::assertIsArray($aDecoded,
			"get_attribute() did not render the tag set as a JSON array, got: $sRendered");
		static::assertSame(['phpunitnet', 'phpunitprio'], $aDecoded,
			'The rendered tags must be the tag codes, unsorted-by-rendering, boundaries preserved.');
	}

	/**
	 * An empty tag set renders as a JSON empty array: a legitimate value that
	 * survives screening, distinct from the single space it used to cast to
	 * (#85, Case 3) and from '' (withheld credential).
	 */
	public function testEmptyTagSetRendersAsJsonEmptyArray(): void
	{
		if (!MetaModel::IsValidClass('FAQ')) {
			static::markTestSkipped('FAQ class (itop-faq-light) not present in this datamodel.');
		}

		// CreateObjectWithTagSet() sets no tag, so the tag set stays empty.
		$oFaq = $this->CreateObjectWithTagSet();

		$oTools = new AIObjectTools();
		$oTools->setContext($oFaq);

		static::assertSame('[]', $oTools->get_attribute('domains'),
			"An empty tag set must render as '[]', not ' ' (the value it used to cast to, #85 Case 3).");
	}

	/**
	 * A link set must reach the model as the same structure the core REST/JSON
	 * export produces: one entry per link, each holding the link attributes
	 * with the back-reference to the host object skipped. The backbone of
	 * #85 Case 2: the rendering used to be '', indistinguishable from a
	 * withheld credential.
	 */
	public function testLinkSetRenderingIsRestConsistentArrayOfEntries(): void
	{
		if (!MetaModel::IsValidClass('lnkFunctionalCI')) {
			static::markTestSkipped('lnkFunctionalCI class not present in this datamodel.');
		}

		$oServer = $this->CreateServer(85);
		$oTicket = $this->CreateUserRequest(85);

		$oLink = $this->createObject('lnkFunctionalCI', array(
			'functionalci_id' => $oServer->GetKey(),
			'ticket_id' => $oTicket->GetKey(),
		));
		$this->debug('Created '.$oLink->GetKey().' link between server and ticket');
		$this->ReloadObject($oTicket);

		$aFiltered = AIObjectTools::GetFilteredAttributeValues($oTicket, array('functionalcis_list'));
		static::assertArrayHasKey('functionalcis_list', $aFiltered);
		static::assertNotSame('', $aFiltered['functionalcis_list'],
			'A rendered link set must never collide with the "withheld credential" marker (old behaviour, #85 Case 2).');

		$aDecoded = json_decode($aFiltered['functionalcis_list'], true);
		static::assertIsArray($aDecoded);
		static::assertCount(1, $aDecoded);
		static::assertSame($oLink->GetKey(), $aDecoded[0]['id']);
		// Cast to string, as AttributeExternalKey::GetForJSON() does in the
		// REST/JSON export — the representation this rendering must match.
		static::assertSame((string) $oServer->GetKey(), $aDecoded[0]['functionalci_id'],
			'The link entry must carry the link attributes like the REST export does.');
		static::assertArrayNotHasKey('ticket_id', $aDecoded[0],
			'The back-reference to the host object must be skipped, like ObjectResult::MakeResultValue() does.');
	}

	/**
	 * An empty link set renders as a JSON empty array: a legitimate value that
	 * survives screening, distinct both from '' (withheld) and from the old
	 * behaviour, where the field was dropped altogether.
	 */
	public function testEmptyLinkSetRendersAsJsonEmptyArray(): void
	{
		if (!MetaModel::IsValidClass('lnkFunctionalCI')) {
			static::markTestSkipped('lnkFunctionalCI class not present in this datamodel.');
		}

		$oTicket = $this->CreateUserRequest(86);

		$aFiltered = AIObjectTools::GetFilteredAttributeValues($oTicket, array('functionalcis_list'));
		static::assertSame('[]', $aFiltered['functionalcis_list'],
			"An empty link set must render as '[]' so that callers can tell it apart from a withheld value.");
	}

	public function sensitiveTypeProvider(): array
	{
		$aCases = [];
		foreach (self::SENSITIVE_TYPES as $sType) {
			$aCases[$sType] = [$sType];
		}

		return $aCases;
	}

	/**
	 * A credential-bearing attribute on the LINKED class must be withheld inside
	 * the link-set entry: rendered as '*****', never as its value (#93). The
	 * top-level filter in ResolveFilteredAttributeValue() does not reach nested
	 * values — MakeResultValueAsArray() iterates the linked class's attributes
	 * itself.
	 *
	 * The fixture is DISCOVERED from the datamodel (see
	 * findLinkSetWithLinkedAttributeOfType()): stock models have no link set
	 * whose linked class carries a credential-bearing attribute, so the test
	 * skips there; a custom extension datamodel that has one is exercised.
	 * Nothing is written to the database — the filter decides on attribute
	 * definitions, so an in-memory link set exercises the same code path
	 * (see AIObjectToolsTest's class doc for the same reasoning).
	 *
	 * AttributeOneWayPassword is covered for completeness: its unfiltered
	 * GetForJSON() already yields '*****' (ormPassword::__toString()), so the
	 * regression signal comes from AttributePassword and AttributeEncryptedString.
	 *
	 * @dataProvider sensitiveTypeProvider
	 */
	public function testLinkSetEntryWithholdsCredentialBearingLinkedAttribute(string $sType): void
	{
		$aFixture = $this->findLinkSetWithLinkedAttributeOfType($sType);
		if ($aFixture === null) {
			static::markTestSkipped(
				"No link set whose linked class carries an $sType attribute in this "
				.'datamodel — the nested credential filter needs a custom extension to be exercised.');
		}
		[$sHostClass, $sLnkAttCode, $sLinkedClass, $sSensitiveAttCode] = $aFixture;

		$oHost = MetaModel::NewObject($sHostClass);
		$oLinked = MetaModel::NewObject($sLinkedClass);
		$oLinked->Set($sSensitiveAttCode, self::PROBE);
		$oHost->Get($sLnkAttCode)->AddItem($oLinked);

		$aFiltered = AIObjectTools::GetFilteredAttributeValues($oHost, [$sLnkAttCode]);
		static::assertArrayHasKey($sLnkAttCode, $aFiltered);
		$sJson = $aFiltered[$sLnkAttCode];
		static::assertNotSame('', $sJson,
			'A rendered link set must never collide with the top-level "withheld credential" marker.');

		$aDecoded = json_decode($sJson, true);
		static::assertIsArray($aDecoded,
			"GetFilteredAttributeValues() did not render the link set as a JSON array, got: $sJson");
		static::assertCount(1, $aDecoded);
		static::assertArrayHasKey($sSensitiveAttCode, $aDecoded[0],
			"The credential-bearing attribute $sLinkedClass::$sSensitiveAttCode was dropped instead of masked.");
		static::assertSame('*****', $aDecoded[0][$sSensitiveAttCode],
			"A link-set entry leaked $sLinkedClass::$sSensitiveAttCode ($sType). "
			.'Nested credential-bearing attributes must be masked like the core REST export does.');
		static::assertStringNotContainsString(self::PROBE, $sJson,
			"The probe value for $sLinkedClass::$sSensitiveAttCode ($sType) appears in the rendered link set.");
		// Control: the rest of the entry is still rendered normally — a filter
		// that withheld the whole entry would pass the assertions above.
		static::assertSame($oLinked->GetKey(), $aDecoded[0]['id'],
			'Non-credential parts of the link entry must still be rendered.');

		// Both entry points go through the same rendering; assert get_attribute()
		// returns the same masked JSON as GetFilteredAttributeValues().
		$oTools = new AIObjectTools();
		$oTools->setContext($oHost);
		static::assertSame($sJson, $oTools->get_attribute($sLnkAttCode));
	}

	/**
	 * An AttributeExternalField inside a linked object that points at a
	 * credential-bearing attribute is resolved before the check and masked with
	 * '*****' too (#93) — the same rule the core's SanitizeTrait applies to the
	 * external-field case of a link set. Discovered from the datamodel, skipped
	 * when no such combination exists.
	 */
	public function testLinkSetEntryWithholdsExternalFieldPointingAtCredential(): void
	{
		$aFixture = $this->findLinkSetWithExternalFieldToSensitive();
		if ($aFixture === null) {
			static::markTestSkipped(
				'No link set whose linked class has an AttributeExternalField pointing at a '
				.'credential-bearing attribute in this datamodel — the nested external-field '
				.'filter needs a custom extension to be exercised.');
		}
		[$sHostClass, $sLnkAttCode, $sLinkedClass, $sExtFieldAttCode, $sExtKeyAttCode, $sTargetClass, $sTargetAttCode] = $aFixture;

		// External fields are read-only; the value comes from the target object.
		// Setting the external key to the target object initializes the dependent
		// external fields from it (DBObject::Set) — no database involved.
		$oRemote = MetaModel::NewObject($sTargetClass);
		$oRemote->Set($sTargetAttCode, self::PROBE);

		$oHost = MetaModel::NewObject($sHostClass);
		$oLinked = MetaModel::NewObject($sLinkedClass);
		$oLinked->Set($sExtKeyAttCode, $oRemote);
		$oHost->Get($sLnkAttCode)->AddItem($oLinked);

		$aFiltered = AIObjectTools::GetFilteredAttributeValues($oHost, [$sLnkAttCode]);
		static::assertArrayHasKey($sLnkAttCode, $aFiltered);
		$sJson = $aFiltered[$sLnkAttCode];

		$aDecoded = json_decode($sJson, true);
		static::assertIsArray($aDecoded,
			"GetFilteredAttributeValues() did not render the link set as a JSON array, got: $sJson");
		static::assertCount(1, $aDecoded);
		static::assertArrayHasKey($sExtFieldAttCode, $aDecoded[0],
			"The external field $sLinkedClass::$sExtFieldAttCode was dropped instead of masked.");
		static::assertSame('*****', $aDecoded[0][$sExtFieldAttCode],
			"A link-set entry leaked $sLinkedClass::$sExtFieldAttCode, whose target "
			."$sTargetClass::$sTargetAttCode is credential-bearing.");
		static::assertStringNotContainsString(self::PROBE, $sJson,
			"The probe value behind $sLinkedClass::$sExtFieldAttCode appears in the rendered link set.");
	}

	// ---------------------------------------------------------------- Helpers

	/**
	 * First concrete host class with a link set whose linked class carries a
	 * direct attribute of the given credential-bearing type, excluding the
	 * back-reference to the host object (which the renderer skips anyway).
	 *
	 * @param string $sType Unqualified attribute class name (see SENSITIVE_TYPES).
	 * @return array{0: string, 1: string, 2: string, 3: string}|null
	 *         host class, link-set attribute code, linked class, sensitive attribute code
	 */
	private function findLinkSetWithLinkedAttributeOfType(string $sType): ?array
	{
		foreach (MetaModel::GetClasses() as $sHostClass) {
			if (MetaModel::IsAbstract($sHostClass)) {
				continue;
			}
			foreach (MetaModel::ListAttributeDefs($sHostClass) as $sLnkAttCode => $oLnkAttDef) {
				if (!($oLnkAttDef instanceof AttributeLinkedSet)) {
					continue;
				}
				$sLinkedClass = $oLnkAttDef->GetLinkedClass();
				if (MetaModel::IsAbstract($sLinkedClass)) {
					continue;
				}
				$sExtKeyToMe = $oLnkAttDef->GetExtKeyToMe();
				foreach (MetaModel::ListAttributeDefs($sLinkedClass) as $sSensitiveAttCode => $oAttDef) {
					if ($sSensitiveAttCode == $sExtKeyToMe) {
						continue;
					}
					if ($oAttDef instanceof $sType) {
						return [$sHostClass, $sLnkAttCode, $sLinkedClass, $sSensitiveAttCode];
					}
				}
			}
		}

		return null;
	}

	/**
	 * First concrete host class with a link set whose linked class has an
	 * AttributeExternalField directly pointing at a credential-bearing
	 * attribute on another class. External fields resolving to the host object
	 * itself are excluded — the renderer skips them as back-references.
	 *
	 * @return array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string, 6: string}|null
	 *         host class, link-set attribute code, linked class, external field code,
	 *         external key code, concrete target class, target attribute code
	 */
	private function findLinkSetWithExternalFieldToSensitive(): ?array
	{
		foreach (MetaModel::GetClasses() as $sHostClass) {
			if (MetaModel::IsAbstract($sHostClass)) {
				continue;
			}
			foreach (MetaModel::ListAttributeDefs($sHostClass) as $sLnkAttCode => $oLnkAttDef) {
				if (!($oLnkAttDef instanceof AttributeLinkedSet)) {
					continue;
				}
				$sLinkedClass = $oLnkAttDef->GetLinkedClass();
				if (MetaModel::IsAbstract($sLinkedClass)) {
					continue;
				}
				$sExtKeyToMe = $oLnkAttDef->GetExtKeyToMe();
				foreach (MetaModel::ListAttributeDefs($sLinkedClass) as $sExtFieldAttCode => $oExtFieldAttDef) {
					if (!($oExtFieldAttDef instanceof AttributeExternalField)) {
						continue;
					}
					if ($oExtFieldAttDef->GetKeyAttCode() == $sExtKeyToMe) {
						continue;
					}
					$sTargetClass = $oExtFieldAttDef->GetTargetClass();
					$sTargetAttCode = $oExtFieldAttDef->GetExtAttCode();
					try {
						$oTargetAttDef = MetaModel::GetAttributeDef($sTargetClass, $sTargetAttCode);
					} catch (\Exception $e) {
						continue;
					}
					$bSensitive = false;
					foreach (self::SENSITIVE_TYPES as $sType) {
						if ($oTargetAttDef instanceof $sType) {
							$bSensitive = true;
							break;
						}
					}
					if (!$bSensitive) {
						continue;
					}
					$sConcreteTargetClass = $this->findConcreteTargetClass($sTargetClass, $sTargetAttCode);
					if ($sConcreteTargetClass === null) {
						continue;
					}
					return [
						$sHostClass,
						$sLnkAttCode,
						$sLinkedClass,
						$sExtFieldAttCode,
						$oExtFieldAttDef->GetKeyAttCode(),
						$sConcreteTargetClass,
						$sTargetAttCode,
					];
				}
			}
		}

		return null;
	}

	/**
	 * The class to instantiate for the target of an external field: the target
	 * class itself if concrete, otherwise the first concrete child class that
	 * carries the attribute (e.g. OAuthClient::client_secret is declared on the
	 * abstract OAuthClient and inherited by OAuthClientAzure).
	 */
	private function findConcreteTargetClass(string $sTargetClass, string $sTargetAttCode): ?string
	{
		if (!MetaModel::IsAbstract($sTargetClass)) {
			return $sTargetClass;
		}
		foreach (MetaModel::EnumChildClasses($sTargetClass) as $sChildClass) {
			if (!MetaModel::IsAbstract($sChildClass) && MetaModel::IsValidAttCode($sChildClass, $sTargetAttCode)) {
				return $sChildClass;
			}
		}

		return null;
	}

	/**
	 * A case log must reach the model as the same structure the core REST/JSON
	 * export produces (AttributeCaseLog::GetForJSON → ormCaseLog::GetForJSON):
	 * {"entries": [...]} oldest entry first, each entry carrying date,
	 * user_login, user_id, message and message_html. Holds both a plain-text
	 * and an HTML entry so both formats are covered (#71).
	 */
	public function testCaseLogRenderingIsRestConsistentEntriesInAscendingOrder(): void
	{
		$oTicket = $this->CreateUserRequest(71, array('public_log' => $this->CreateTwoEntryCaseLog()));

		$aFiltered = AIObjectTools::GetFilteredAttributeValues($oTicket, array('public_log'));
		static::assertArrayHasKey('public_log', $aFiltered);
		static::assertNotSame('', $aFiltered['public_log'],
			'A rendered case log must never collide with the "withheld credential" marker (#71).');
		static::assertStringNotContainsString('==========', $aFiltered['public_log'],
			'The raw log text with its separators must not leak through (#71).');

		$aDecoded = json_decode($aFiltered['public_log'], true);
		static::assertIsArray($aDecoded);
		static::assertSame(array('entries'), array_keys($aDecoded));
		$aEntries = $aDecoded['entries'];
		static::assertCount(2, $aEntries);

		static::assertSame('2026-01-01 09:00:00', $aEntries[0]['date'], 'Entries keep the log order (oldest first), as in the REST export.');
		static::assertSame('', $aEntries[0]['user_login'], 'No login session: ormCaseLog::AddLogEntryFromJSON() takes the user only from the logged-in user when user_id is absent.');
		static::assertSame(0, (int) $aEntries[0]['user_id'], 'No user_id given: the entry is attributed through user_login.');
		static::assertSame('Plain text entry', $aEntries[0]['message']);
		static::assertStringContainsString('Plain text entry', $aEntries[0]['message_html']);

		static::assertSame('2026-01-02 10:30:00', $aEntries[1]['date']);
		static::assertSame('', $aEntries[1]['user_login']);
		static::assertSame(0, (int) $aEntries[1]['user_id'], 'No user_id given: the entry is attributed through user_login.');
		static::assertStringContainsString('Agent reply with', $aEntries[1]['message']);
		static::assertStringNotContainsString('<b>', $aEntries[1]['message'], 'message is the plain-text rendering.');
		static::assertStringContainsString('<b>markup</b>', $aEntries[1]['message_html']);

		foreach ($aEntries as $aEntry) {
			static::assertSame(array('date', 'user_login', 'user_id', 'message', 'message_html'), array_keys($aEntry),
				'Default (full) renders the full REST/JSON entry with both message fields.');
		}
	}

	/**
	 * The default test above covers the absent setting; this one sets
	 * ai_caselog_format = 'full' explicitly and expects the same full
	 * REST/JSON entry with both message and message_html.
	 */
	public function testCaseLogRenderingInFullFormatExplicitSetting(): void
	{
		$oTicket = $this->CreateUserRequest(76, array('public_log' => $this->CreateTwoEntryCaseLog()));

		utils::GetConfig()->SetModuleSetting(
			'itomig-ai-base',
			AIObjectTools::SETTING_CASE_LOG_FORMAT,
			AIObjectTools::CASE_LOG_FORMAT_FULL
		);

		$aFiltered = AIObjectTools::GetFilteredAttributeValues($oTicket, array('public_log'));
		$aDecoded = json_decode($aFiltered['public_log'], true);
		$aEntries = $aDecoded['entries'] ?? array();
		static::assertCount(2, $aEntries);

		static::assertSame('Plain text entry', $aEntries[0]['message']);
		static::assertStringContainsString('Agent reply with', $aEntries[1]['message']);
		static::assertStringContainsString('<b>markup</b>', $aEntries[1]['message_html']);

		foreach ($aEntries as $aEntry) {
			static::assertSame(array('date', 'user_login', 'user_id', 'message', 'message_html'), array_keys($aEntry),
				'Explicit full setting renders the full REST/JSON entry with both message fields.');
		}
	}

	/**
	 * With ai_caselog_format = 'html' each entry carries exactly ONE message
	 * field — the HTML representation; no message_html alongside it.
	 */
	public function testCaseLogRenderingInHtmlFormatCarriesHtmlOnly(): void
	{
		$oTicket = $this->CreateUserRequest(74, array('public_log' => $this->CreateTwoEntryCaseLog()));

		utils::GetConfig()->SetModuleSetting(
			'itomig-ai-base',
			AIObjectTools::SETTING_CASE_LOG_FORMAT,
			AIObjectTools::CASE_LOG_FORMAT_HTML
		);

		$aFiltered = AIObjectTools::GetFilteredAttributeValues($oTicket, array('public_log'));
		$aDecoded = json_decode($aFiltered['public_log'], true);
		$aEntries = $aDecoded['entries'] ?? array();
		static::assertCount(2, $aEntries);

		static::assertStringContainsString('Plain text entry', $aEntries[0]['message']);
		static::assertStringContainsString('<b>markup</b>', $aEntries[1]['message'],
			'message must be the HTML rendering when ai_caselog_format is html.');

		foreach ($aEntries as $aEntry) {
			static::assertSame(array('date', 'user_login', 'user_id', 'message'), array_keys($aEntry));
		}
	}

	/**
	 * With ai_caselog_format = 'text' the single message field carries the
	 * plain-text form: the HTML entry is converted (utils::HtmlToText()), the
	 * plain-text entry stays as written.
	 */
	public function testCaseLogRenderingInTextFormatCarriesPlainText(): void
	{
		$oTicket = $this->CreateUserRequest(75, array('public_log' => $this->CreateTwoEntryCaseLog()));

		utils::GetConfig()->SetModuleSetting(
			'itomig-ai-base',
			AIObjectTools::SETTING_CASE_LOG_FORMAT,
			AIObjectTools::CASE_LOG_FORMAT_TEXT
		);

		$aFiltered = AIObjectTools::GetFilteredAttributeValues($oTicket, array('public_log'));
		$aDecoded = json_decode($aFiltered['public_log'], true);
		$aEntries = $aDecoded['entries'] ?? array();
		static::assertCount(2, $aEntries);

		static::assertSame('Plain text entry', $aEntries[0]['message']);
		static::assertStringContainsString('Agent reply with', $aEntries[1]['message']);
		static::assertStringNotContainsString('<b>', $aEntries[1]['message'],
			'message must be the plain-text rendering when ai_caselog_format is text.');

		foreach ($aEntries as $aEntry) {
			static::assertSame(array('date', 'user_login', 'user_id', 'message'), array_keys($aEntry));
		}
	}

	/**
	 * The format setting: default full, explicit full/html/text accepted
	 * (case-insensitive, trimmed), unknown or non-string values fall back to
	 * the default instead of breaking the read.
	 */
	public function testResolveCaseLogFormat(): void
	{
		static::assertSame('full', AIObjectTools::ResolveCaseLogFormat(null));
		static::assertSame('full', AIObjectTools::ResolveCaseLogFormat(''));
		static::assertSame('full', AIObjectTools::ResolveCaseLogFormat('full'));
		static::assertSame('html', AIObjectTools::ResolveCaseLogFormat('html'));
		static::assertSame('text', AIObjectTools::ResolveCaseLogFormat('text'));
		static::assertSame('text', AIObjectTools::ResolveCaseLogFormat(' Text '));
		static::assertSame('full', AIObjectTools::ResolveCaseLogFormat('markdown'));
		static::assertSame('full', AIObjectTools::ResolveCaseLogFormat(42));
		static::assertSame('full', AIObjectTools::ResolveCaseLogFormat(array('text')));
	}

	/**
	 * A case log with two entries — a plain-text one and an HTML one — added
	 * oldest first, the order iTop appends them to a real log. ormCaseLog
	 * keeps entries in insertion order (m_aIndex[] append) and GetForJSON()
	 * reverses GetAsArray() to print the latest entry first, so the fixture
	 * yields the two entries in ascending order. No user_id is given:
	 * ormCaseLog accepts a user_id only for a logged-in administrator, and
	 * the tests run without a login session. Without user_id the core takes
	 * the author from the logged-in user (UserRights), which is empty here,
	 * so user_login renders as ''.
	 */
	private function CreateTwoEntryCaseLog(): ormCaseLog
	{
		$oCaseLog = new ormCaseLog();
		$oCaseLog->AddLogEntryFromJSON(json_decode(json_encode(array(
			'date' => '2026-01-01 09:00:00',
			'user_login' => 'Administrator',
			'format' => ormCaseLog::ENUM_FORMAT_TEXT,
			'message' => 'Plain text entry',
		))));
		$oCaseLog->AddLogEntryFromJSON(json_decode(json_encode(array(
			'date' => '2026-01-02 10:30:00',
			'user_login' => 'Administrator',
			'format' => ormCaseLog::ENUM_FORMAT_HTML,
			'message' => '<p>Agent reply with <b>markup</b></p>',
		))));

		return $oCaseLog;
	}

	/**
	 * An empty case log renders as {"entries":[]}: a legitimate value that
	 * survives screening, distinct from '' (withheld) — the old string cast
	 * returned '' for an empty log (#71).
	 */
	public function testEmptyCaseLogRendersAsEntriesObject(): void
	{
		$oTicket = $this->CreateUserRequest(72);

		$aFiltered = AIObjectTools::GetFilteredAttributeValues($oTicket, array('public_log'));
		static::assertSame('{"entries":[]}', $aFiltered['public_log'],
			'An empty case log must render as {"entries":[]}, not \'\' (#71).');
	}

	/**
	 * describe_object() reports a case log as type 'CaseLog' (MapAttributeType),
	 * not as the generic 'String' it fell through to before.
	 */
	public function testDescribeObjectReportsCaseLogType(): void
	{
		$oTicket = $this->CreateUserRequest(73);

		$oTools = new AIObjectTools();
		$oTools->setContext($oTicket);
		$aSchema = json_decode($oTools->describe_object(), true);

		static::assertIsArray($aSchema);
		static::assertArrayHasKey('public_log', $aSchema['attributes']);
		static::assertSame('CaseLog', $aSchema['attributes']['public_log']['type']);
	}
}
