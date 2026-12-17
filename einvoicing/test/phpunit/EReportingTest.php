<?php
/* Copyright (C) 2026		Pierre Grasswill		<da.grumpf@gmail.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 * or see https://www.gnu.org/
 */

/**
 *      \file       test/phpunit/EReportingTest.php
 *      \ingroup    test
 *      \brief      PHPUnit test for the e-reporting of the B2C sales and of their cash-ins (issue #1255).
 *      \remarks    To run this script as CLI: phpunit filename.php
 */

global $conf, $user, $langs, $db;

// See VatPointDateCodeTest for why DOLIBARR_HTDOCS is honoured before the relative path.
$dolibarrHtdocs = getenv('DOLIBARR_HTDOCS');
if (!$dolibarrHtdocs) {
	$dolibarrHtdocs = dirname(__FILE__) . '/../../htdocs';
}
if (!file_exists($dolibarrHtdocs . '/master.inc.php')) {
	throw new \RuntimeException('Could not locate master.inc.php under "' . $dolibarrHtdocs . '/". Set the environment variable (export DOLIBARR_HTDOCS=...) to the htdocs directory of the Dolibarr instance to test against.');
}

require_once $dolibarrHtdocs . '/master.inc.php';
require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT . '/compta/facture/class/facture.class.php';
require_once DOL_DOCUMENT_ROOT . '/core/lib/files.lib.php';
dol_include_once('einvoicing/class/utils/EReporting.class.php');
dol_include_once('einvoicing/class/providers/TestPDPProvider.class.php');
require_once __DIR__ . '/CommonClassTestCompat.inc.php';

$conf->global->MAIN_DISABLE_ALL_MAILS = 1;


/**
 * Platform that records what it is sent and answers with ids, the way SuperPDP does.
 */
class EReportingRecordingProvider extends TestPDPProvider
{
	/** @var array<int,array<int,array<string,mixed>>> */
	public $sent = array();

	/** @var int */
	public $statusCode = 200;

	/**
	 * Record the transactions and answer each with an id.
	 *
	 * @param array<int,array<string,mixed>>	$transactions	Transactions
	 * @return array{status_code:int,response:mixed}
	 */
	public function eReportingSendB2CTransactions($transactions)
	{
		$this->sent[] = array_values($transactions);
		if ($this->statusCode !== 200) {
			return array('status_code' => $this->statusCode, 'response' => 'Error 400 - refused');
		}
		$data = array();
		foreach (array_values($transactions) as $i => $transaction) {
			$data[] = $transaction + array('id' => 1000 + count($this->sent) * 10 + $i);
		}

		return array('status_code' => 200, 'response' => array('data' => $data));
	}

	/** @var string[] Flux 10 deposited */
	public $flux10 = array();

	/** @var bool */
	public $acceptsCorrective = true;

	/**
	 * Matricule of the platform.
	 *
	 * @return array{id:string,name:string}
	 */
	public function eReportingSender(): array
	{
		return array('id' => '0111', 'name' => 'TEST PDP');
	}

	/**
	 * Id of the company declaring.
	 *
	 * @return string
	 */
	public function eReportingIssuerId()
	{
		return '315143296';
	}

	/**
	 * Whether a corrective file is taken.
	 *
	 * @return bool
	 */
	public function eReportingAcceptsCorrective()
	{
		return $this->acceptsCorrective;
	}

	/**
	 * Record the flux 10 deposited and answer with a flow id.
	 *
	 * @param string	$filePath	Path of the flux 10
	 * @return array{status_code:int,response:mixed}
	 */
	public function eReportingSendFlux10($filePath)
	{
		$this->flux10[] = (string) file_get_contents($filePath);

		return array('status_code' => 202, 'response' => array('flowId' => 'frr_' . count($this->flux10)));
	}
}


/**
 * E-reporting whose collection is a fixture, the payments of a past month.
 */
class EReportingFixedCollection extends EInvoicingEReporting
{
	/** @var array<int,array<string,mixed>> */
	public $payments = array();

	/**
	 * Collection of the fixture.
	 *
	 * @param int	$dateStart	First day of the period
	 * @param int	$dateEnd	Last day of the period
	 * @param bool	$byPayment	Invoices paid in the period
	 * @return array<string,array<int|string,mixed>>
	 */
	public function collect($dateStart, $dateEnd, $byPayment = false)
	{
		return array('invoices' => array(), 'payments' => $this->payments, 'b2bint' => array(), 'b2bint_invoices' => array(), 'b2bint_payments' => array(), 'b2bint_errors' => array(), 'b2bint_payment_errors' => array());
	}
}


/**
 * Class for PHPUnit tests
 *
 * @backupGlobals disabled
 * @backupStaticAttributes enabled
 * @remarks	backupGlobals must be disabled to have db,conf,user and lang not erased.
 */
class EReportingTest extends CommonClassTest
{
	/**
	 * An invoice line held in memory.
	 *
	 * @param int	$type		Product::TYPE_PRODUCT (0), TYPE_SERVICE (1), or 9 for a title
	 * @param float	$rate		VAT rate
	 * @param float	$ht			Total HT
	 * @return FactureLigne
	 */
	private function line($type, $rate, $ht)
	{
		global $db;

		$line = new FactureLigne($db);
		$line->product_type = $type;
		$line->tva_tx = $rate;
		$line->total_ht = $ht;
		$line->total_tva = (float) price2num($ht * $rate / 100, 'MT');
		$line->total_ttc = $line->total_ht + $line->total_tva;

		return $line;
	}

	/**
	 * A B2C invoice held in memory: a private individual, French unless told otherwise.
	 *
	 * @param FactureLigne[]	$lines		Lines
	 * @param string			$country	Country code of the buyer
	 * @return Facture
	 */
	private function invoice($lines, $country = 'FR')
	{
		global $db;

		$thirdparty = new Societe($db);
		$thirdparty->name = 'Particulier';
		$thirdparty->typent_code = 'TE_PRIVATE';
		$thirdparty->country_code = $country;

		$invoice = new Facture($db);
		$invoice->id = 999999;
		$invoice->ref = 'FA-EREPORTING';
		$invoice->type = Facture::TYPE_STANDARD;
		$invoice->date = dol_mktime(12, 0, 0, 11, 16, 2026);
		$invoice->thirdparty = $thirdparty;
		$invoice->lines = $lines;

		return $invoice;
	}

	/**
	 * The VAT regime comes from the core setup: VAT not used, then the VAT return frequency.
	 *
	 * @return void
	 */
	public function testVatRegimeFromSetup()
	{
		global $conf, $mysoc;

		$savedAssuj = $mysoc->tva_assuj;
		$savedReturn = getDolGlobalString('MAIN_INFO_VAT_RETURN');

		$mysoc->tva_assuj = 0;
		$this->assertSame('vat_exemption', EInvoicingEReporting::getVatRegimeFromSetup()['regime']);

		$mysoc->tva_assuj = 1;
		$expected = array('1' => 'monthly', '2' => 'quarterly', '3' => 'simplified', '0' => '', '' => '');
		foreach ($expected as $value => $regime) {
			$conf->global->MAIN_INFO_VAT_RETURN = (string) $value;
			$this->assertSame($regime, EInvoicingEReporting::getVatRegimeFromSetup()['regime'], 'MAIN_INFO_VAT_RETURN=' . $value);
		}

		$mysoc->tva_assuj = $savedAssuj;
		$conf->global->MAIN_INFO_VAT_RETURN = $savedReturn;
	}

	/**
	 * Goods and services are told apart (G1.68), titles left out, and a sale abroad without French VAT is TNT1.
	 *
	 * @return void
	 */
	public function testLineCategory()
	{
		$this->assertSame('TLB1', EInvoicingEReporting::lineCategory($this->line(0, 20, 100), 'FR'));
		$this->assertSame('TPS1', EInvoicingEReporting::lineCategory($this->line(1, 20, 100), 'FR'));
		$this->assertSame('', EInvoicingEReporting::lineCategory($this->line(9, 0, 0), 'FR'));
		$this->assertSame('TNT1', EInvoicingEReporting::lineCategory($this->line(0, 0, 100), 'US'));
		$this->assertSame('TLB1', EInvoicingEReporting::lineCategory($this->line(0, 20, 100), 'BE'));
	}

	/**
	 * One transaction per category, its amounts split by VAT rate and summed up.
	 *
	 * @return void
	 */
	public function testBuildTransactionsPerCategoryAndRate()
	{
		global $conf;

		$savedSellService = getDolGlobalString('TAX_MODE_SELL_SERVICE');
		$savedSellProduct = getDolGlobalString('TAX_MODE_SELL_PRODUCT');
		$conf->global->TAX_MODE_SELL_PRODUCT = 'invoice';
		$conf->global->TAX_MODE_SELL_SERVICE = 'payment';

		$invoice = $this->invoice(array($this->line(0, 20, 100), $this->line(0, 5.5, 50), $this->line(0, 20, 10), $this->line(1, 20, 200), $this->line(9, 0, 0)));
		$transactions = EInvoicingEReporting::buildB2CTransactions($invoice);

		$this->assertSame(array('TLB1', 'TPS1'), array_keys($transactions));
		$goods = $transactions['TLB1'];
		$this->assertSame('2026-11-16', $goods['date']);
		$this->assertSame('SE', $goods['role_code']);
		$this->assertSame('160.00', $goods['tax_exclusive_amount']);
		$this->assertSame('24.75', $goods['tax_total']);
		$this->assertSame(array(
			array('tax_percent' => '20.00', 'taxable_amount' => '110.00', 'tax_total' => '22.00'),
			array('tax_percent' => '5.50', 'taxable_amount' => '50.00', 'tax_total' => '2.75'),
		), $goods['tax_subtotals']);
		$this->assertArrayNotHasKey('tax_due_date_type_code', $goods, 'Goods taxed on the invoice: nothing to declare');
		$this->assertSame('72', $transactions['TPS1']['tax_due_date_type_code'], 'Services taxed on collection');

		$conf->global->TAX_MODE_SELL_SERVICE = 'invoice';
		$this->assertSame('5', EInvoicingEReporting::buildB2CTransactions($invoice)['TPS1']['tax_due_date_type_code'], 'Debits option (G1.67)');

		$conf->global->TAX_MODE_SELL_SERVICE = $savedSellService;
		$conf->global->TAX_MODE_SELL_PRODUCT = $savedSellProduct;
	}

	/**
	 * A credit note reports negative amounts.
	 *
	 * @return void
	 */
	public function testCreditNoteIsNegative()
	{
		$invoice = $this->invoice(array($this->line(0, 20, -100)));
		$invoice->type = Facture::TYPE_CREDIT_NOTE;

		$transaction = EInvoicingEReporting::buildB2CTransactions($invoice)['TLB1'];
		$this->assertSame('-100.00', $transaction['tax_exclusive_amount']);
		$this->assertSame('-20.00', $transaction['tax_total']);
	}

	/**
	 * Only a sale to a foreign company leaves the B2C e-reporting.
	 *
	 * @return void
	 */
	public function testIsB2C()
	{
		$invoice = $this->invoice(array());
		$this->assertTrue(EInvoicingEReporting::isB2C($invoice));

		$invoice->thirdparty->typent_code = 'TE_SMALL';
		$invoice->thirdparty->tva_intra = 'FR40303265045';
		$this->assertTrue(EInvoicingEReporting::isB2C($invoice), 'French company out of the e-invoicing scope (not VAT registered...)');

		$invoice->thirdparty->country_code = 'DE';
		$invoice->thirdparty->tva_intra = 'DE136695976';
		$this->assertFalse(EInvoicingEReporting::isB2C($invoice), 'Foreign company: B2B international');
	}

	/**
	 * A cash-in settling two invoices is split by rate on each and summed per rate.
	 *
	 * @return void
	 */
	public function testBuildPaymentSumsRatesOverInvoices()
	{
		global $conf, $db;

		$savedSellService = getDolGlobalString('TAX_MODE_SELL_SERVICE');
		$savedSellProduct = getDolGlobalString('TAX_MODE_SELL_PRODUCT');
		$conf->global->TAX_MODE_SELL_PRODUCT = 'invoice';
		$conf->global->TAX_MODE_SELL_SERVICE = 'payment';

		$first = $this->invoice(array($this->line(1, 20, 100)));
		$second = $this->invoice(array($this->line(1, 20, 50), $this->line(1, 10, 100)));
		$ereporting = new EInvoicingEReporting($db);

		$payment = $ereporting->buildB2CPayment(dol_mktime(12, 0, 0, 11, 20, 2026), array(
			1 => array('invoice' => $first, 'amount' => 120.0),
			2 => array('invoice' => $second, 'amount' => 170.0),
		));

		$this->assertSame('2026-11-20', $payment['date']);
		$amounts = array();
		foreach ($payment['subtotals'] as $subtotal) {
			$amounts[$subtotal['tax_percent']] = $subtotal['amount'];
		}
		$this->assertSame(array('20.00' => '180.00', '10.00' => '110.00'), $amounts);
		$this->assertNull($ereporting->buildB2CPayment(dol_now(), array()), 'Nothing settled, nothing to report');

		// Goods taxed on the invoice: only the share of the services is reported (half paid, half of 110)
		$mixed = $this->invoice(array($this->line(0, 20, 60), $this->line(0, 5.5, 20), $this->line(1, 10, 100)));
		$payment = $ereporting->buildB2CPayment(dol_now(), array(3 => array('invoice' => $mixed, 'amount' => 101.55)));
		$this->assertSame(array(array('tax_percent' => '10.00', 'amount' => '55.00', 'currency_code' => $conf->currency)), $payment['subtotals']);

		$goods = $this->invoice(array($this->line(0, 20, 100)));
		$this->assertNull($ereporting->buildB2CPayment(dol_now(), array(4 => array('invoice' => $goods, 'amount' => 120.0))), 'Goods taxed on the invoice: no payment data');

		$conf->global->TAX_MODE_SELL_SERVICE = $savedSellService;
		$conf->global->TAX_MODE_SELL_PRODUCT = $savedSellProduct;
	}

	/**
	 * Only the transactions not sent yet are sent, and the ids the platform gives are kept.
	 *
	 * @return void
	 */
	public function testSendInvoiceKeepsIdsAndSkipsWhatWasSent()
	{
		global $db;

		$invoice = $this->invoice(array($this->line(0, 20, 100), $this->line(1, 20, 50)));
		$ereporting = new EInvoicingEReporting($db);
		$provider = new EReportingRecordingProvider($db);

		$entry = array('invoice' => $invoice, 'transactions' => EInvoicingEReporting::buildB2CTransactions($invoice), 'sent' => array('TLB1' => 42));
		$this->assertSame(1, $ereporting->sendInvoice($provider, $entry));
		$this->assertCount(1, $provider->sent[0]);
		$this->assertSame('TPS1', $provider->sent[0][0]['category_code']);

		$einvoicing = new EInvoicing($db);
		$stored = json_decode((string) $einvoicing->getExtraFieldValue($invoice->id, 'facture', EInvoicingEReporting::PROP_TRANSACTIONS), true);
		$this->assertSame(array('TLB1' => 42, 'TPS1' => 1010), $stored);

		$entry['sent'] = $stored;
		$this->assertSame(0, $ereporting->sendInvoice($provider, $entry), 'Everything sent: nothing sent again');
		$this->assertCount(1, $provider->sent);
	}

	/**
	 * A refusal of the platform is reported and nothing is marked as sent.
	 *
	 * @return void
	 */
	public function testSendInvoiceRefused()
	{
		global $db;

		$invoice = $this->invoice(array($this->line(0, 20, 100)));
		$invoice->id = 999998;
		$ereporting = new EInvoicingEReporting($db);
		$provider = new EReportingRecordingProvider($db);
		$provider->statusCode = 400;

		$entry = array('invoice' => $invoice, 'transactions' => EInvoicingEReporting::buildB2CTransactions($invoice), 'sent' => array());
		$this->assertSame(-1, $ereporting->sendInvoice($provider, $entry));
		$this->assertStringContainsString('refused', implode(' ', $ereporting->errors));

		$einvoicing = new EInvoicing($db);
		$this->assertNull($einvoicing->getExtraFieldValue($invoice->id, 'facture', EInvoicingEReporting::PROP_TRANSACTIONS));
	}

	/**
	 * A past period is deposited IN once; the same data are not deposited again; changed data go as RE,
	 * unless the platform refuses a corrective file from its client.
	 *
	 * @return void
	 */
	public function testSendFlux10InitialThenCorrective()
	{
		global $db, $conf;

		if (!isset($conf->einvoicing)) {
			$conf->einvoicing = new stdClass();
		}
		$savedDir = $conf->einvoicing->dir_output ?? null;
		$conf->einvoicing->dir_output = sys_get_temp_dir() . '/phpunit-ereporting-' . getmypid();
		$start = dol_mktime(0, 0, 0, 11, 1, 2025);
		$end = dol_mktime(23, 59, 59, 11, 30, 2025);
		$ereporting = new EReportingFixedCollection($db);
		$ereporting->payments = array(7 => array('ref' => 'P7', 'date' => dol_mktime(12, 0, 0, 11, 5, 2025), 'payment' => array('date' => '2025-11-05', 'subtotals' => array(array('tax_percent' => '20.00', 'amount' => '120.00', 'currency_code' => 'EUR')))));
		$provider = new EReportingRecordingProvider($db);
		$kind = EInvoicingEReportingFlux10::KIND_PAYMENT;

		$this->assertSame(1, $ereporting->sendFlux10($provider, $kind, $start, $end), implode(' ', $ereporting->errors));
		$this->assertStringContainsString('<TypeCode>IN</TypeCode>', $provider->flux10[0]);
		$this->assertSame(0, $ereporting->sendFlux10($provider, $kind, $start, $end), 'Same data: nothing deposited again');

		$ereporting->payments[7]['payment']['subtotals'][0]['amount'] = '150.00';
		$provider->acceptsCorrective = false;
		$this->assertSame(-1, $ereporting->sendFlux10($provider, $kind, $start, $end));
		$this->assertCount(1, $provider->flux10);
		$provider->acceptsCorrective = true;
		$this->assertSame(1, $ereporting->sendFlux10($provider, $kind, $start, $end));
		$this->assertStringContainsString('<TypeCode>RE</TypeCode>', $provider->flux10[1]);
		$this->assertStringContainsString('<Amount>150.00</Amount>', $provider->flux10[1]);

		$log = EInvoicingEReporting::readFlux10Log($kind, $start, $end);
		$this->assertSame(array('IN', 'RE'), array_column($log, 'typecode'));
		$this->assertSame(array('frr_1', 'frr_2'), array_column($log, 'flowid'));
		$this->assertFileExists(EInvoicingEReporting::flux10Dir($kind, $start, $end) . '/' . $log[1]['file']);

		dol_delete_dir_recursive($conf->einvoicing->dir_output);
		$conf->einvoicing->dir_output = $savedDir;
	}

	/**
	 * A period not over yet is not deposited (rule G7.43).
	 *
	 * @return void
	 */
	public function testSendFlux10RefusesAPeriodNotOver()
	{
		global $db;

		$ereporting = new EReportingFixedCollection($db);
		$provider = new EReportingRecordingProvider($db);

		$this->assertSame(-1, $ereporting->sendFlux10($provider, EInvoicingEReportingFlux10::KIND_PAYMENT, dol_now() - 86400, dol_now() + 86400));
		$this->assertCount(0, $provider->flux10);
	}
}
