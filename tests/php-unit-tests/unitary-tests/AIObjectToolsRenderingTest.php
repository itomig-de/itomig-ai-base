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
 * Regression coverage for #71:
 *  - case logs used to come out as the raw log text (ormCaseLog::__toString(),
 *    "==========" separators) or '' when the log was empty — the latter again
 *    indistinguishable from a withheld credential.
 *
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

namespace Itomig\iTop\AiBase\Test;

use Combodo\iTop\Test\UnitTest\ItopDataTestCase;
use Itomig\iTop\Extension\AIBase\Helper\AIObjectTools;
use MetaModel;
use ormCaseLog;
use ormTagSet;

class AIObjectToolsRenderingTest extends ItopDataTestCase
{
	const CREATE_TEST_ORG = true;

	protected function setUp(): void
	{
		parent::setUp();
		$this->RequireOnceItopFile('/env-production/itomig-ai-base/vendor/autoload.php');
	}

	/**
	 * A tag set must reach the model as the same JSON array the core REST/JSON
	 * export produces (AttributeTagSet::GetForJSON), never as a ", "-joined
	 * string. Deliberately includes a tag containing a space, the case that
	 * made the old rendering ambiguous; the empty set, which used to cast to
	 * a single space, has its own sibling test below (#85, Case 3).
	 */
	public function testTagSetRenderingIsRestConsistentJsonArray(): void
	{
		if (!MetaModel::IsValidClass('FAQ')) {
			static::markTestSkipped('FAQ class (itop-faq-light) not present in this datamodel.');
		}

		$this->CreateTagData('FAQ', 'domains', 'network', 'Network');
		$this->CreateTagData('FAQ', 'domains', 'priority high', 'Priority high');
		$oFaq = $this->CreateObjectWithTagSet();

		$oTags = new ormTagSet('FAQ', 'domains');
		$oTags->Add('network');
		$oTags->Add('priority high');
		$oFaq->Set('domains', $oTags);

		$oTools = new AIObjectTools();
		$oTools->setContext($oFaq);
		$sRendered = $oTools->get_attribute('domains');

		static::assertNotSame('', $sRendered,
			'An empty string means "withheld because credential-bearing" — a tag set is never that.');
		$aDecoded = json_decode($sRendered, true);
		static::assertIsArray($aDecoded,
			"get_attribute() did not render the tag set as a JSON array, got: $sRendered");
		static::assertSame(['network', 'priority high'], $aDecoded,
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

	/**
	 * A case log must reach the model as the same structure the core REST/JSON
	 * export produces (AttributeCaseLog::GetForJSON → ormCaseLog::GetForJSON):
	 * {"entries": [...]} ascending by date, each entry carrying date,
	 * user_login, user_id, message and message_html. Holds both a plain-text
	 * and an HTML entry so both formats are covered (#71).
	 */
	public function testCaseLogRenderingIsRestConsistentEntriesInAscendingOrder(): void
	{
		$oCaseLog = new ormCaseLog();
		// AddLogEntryFromJSON() prepends, so adding the newer entry first leaves
		// the older one as the last index entry — the fixture for ascending order.
		$oCaseLog->AddLogEntryFromJSON(json_decode(json_encode(array(
			'date' => '2026-01-02 10:30:00',
			'user_login' => 'Administrator',
			'user_id' => 1,
			'format' => ormCaseLog::ENUM_FORMAT_HTML,
			'message' => '<p>Agent reply with <b>markup</b></p>',
		))));
		$oCaseLog->AddLogEntryFromJSON(json_decode(json_encode(array(
			'date' => '2026-01-01 09:00:00',
			'user_login' => 'Administrator',
			'user_id' => 1,
			'format' => ormCaseLog::ENUM_FORMAT_TEXT,
			'message' => 'Plain text entry',
		))));

		$oTicket = $this->CreateUserRequest(71, array('public_log' => $oCaseLog));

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

		static::assertSame('2026-01-01 09:00:00', $aEntries[0]['date'], 'Entries must be ordered ascending by date.');
		static::assertSame('Administrator', $aEntries[0]['user_login']);
		static::assertSame(1, (int) $aEntries[0]['user_id']);
		static::assertSame('Plain text entry', $aEntries[0]['message']);
		static::assertStringContainsString('Plain text entry', $aEntries[0]['message_html']);

		static::assertSame('2026-01-02 10:30:00', $aEntries[1]['date']);
		static::assertSame('Administrator', $aEntries[1]['user_login']);
		static::assertSame(1, (int) $aEntries[1]['user_id']);
		static::assertStringContainsString('Agent reply with', $aEntries[1]['message']);
		static::assertStringNotContainsString('<b>', $aEntries[1]['message'], 'message is the plain-text rendering.');
		static::assertStringContainsString('<b>markup</b>', $aEntries[1]['message_html']);

		foreach ($aEntries as $aEntry) {
			foreach (array('date', 'user_login', 'user_id', 'message', 'message_html') as $sField) {
				static::assertArrayHasKey($sField, $aEntry);
			}
		}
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
