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
 *      \file       test/phpunit/EReportingFlux10Test.php
 *      \ingroup    test
 *      \brief      PHPUnit test for the aggregated e-reporting file (flux 10) of a period (issue #1255).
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
require_once DOL_DOCUMENT_ROOT . '/compta/facture/class/facture.class.php';
dol_include_once('einvoicing/class/utils/EReportingFlux10.class.php');
require_once __DIR__ . '/CommonClassTestCompat.inc.php';

$conf->global->MAIN_DISABLE_ALL_MAILS = 1;


/**
 * Class for PHPUnit tests
 *
 * @backupGlobals disabled
 * @backupStaticAttributes enabled
 * @remarks	backupGlobals must be disabled to have db,conf,user and lang not erased.
 */
class EReportingFlux10Test extends CommonClassTest
{
	/**
	 * Header of a transmission.
	 *
	 * @return array{id:string,typecode:string,datetime:int,sender_id:string,sender_name:string,issuer_id:string,issuer_name:string}
	 */
	private function header()
	{
		return array('id' => '01a283b2-d314-7f03-a960-995e34677a25', 'typecode' => 'IN', 'datetime' => dol_mktime(8, 0, 0, 12, 1, 2026),
			'sender_id' => '0111', 'sender_name' => 'SUPER PDP', 'issuer_id' => '315143296', 'issuer_name' => 'My company');
	}

	/**
	 * An entry of collect() for an invoice: its date and its transactions.
	 *
	 * @param int		$date			Date of the invoice
	 * @param array<string,array<string,mixed>>	$transactions	Transactions by category
	 * @return array{invoice:Facture,transactions:array<string,array<string,mixed>>}
	 */
	private function entry($date, $transactions)
	{
		global $db;

		$invoice = new Facture($db);
		$invoice->date = $date;

		return array('invoice' => $invoice, 'transactions' => $transactions);
	}

	/**
	 * A transaction as EInvoicingEReporting::buildB2CTransactions() makes it.
	 *
	 * @param string	$date		'YYYY-MM-DD'
	 * @param string	$category	TLB1, TPS1...
	 * @param array<string,array{0:string,1:string}>	$rates	Rate => [HT, VAT]
	 * @param string	$dueCode	VAT option code, empty for none
	 * @return array<string,mixed>
	 */
	private function transaction($date, $category, $rates, $dueCode = '')
	{
		$subtotals = array();
		foreach ($rates as $rate => $amounts) {
			$subtotals[] = array('tax_percent' => $rate, 'taxable_amount' => $amounts[0], 'tax_total' => $amounts[1]);
		}
		$transaction = array('date' => $date, 'currency' => 'EUR', 'category_code' => $category, 'tax_subtotals' => $subtotals);
		if ($dueCode !== '') {
			$transaction['tax_due_date_type_code'] = $dueCode;
		}

		return $transaction;
	}

	/**
	 * The periods follow table 13 of the DGFiP external specifications v3.2, by VAT regime.
	 *
	 * @return void
	 */
	public function testGetPeriod()
	{
		$day = function ($y, $m, $d) {
			return dol_mktime(12, 0, 0, $m, $d, $y);
		};
		$period = function ($regime, $kind, $date) {
			$p = EInvoicingEReportingFlux10::getPeriod($regime, $kind, $date);
			return is_array($p) ? dol_print_date($p[0], '%Y%m%d', 'tzserver') . '-' . dol_print_date($p[1], '%Y%m%d', 'tzserver') : null;
		};
		$t = EInvoicingEReportingFlux10::KIND_TRANSACTION;
		$p = EInvoicingEReportingFlux10::KIND_PAYMENT;

		// Réel normal mensuel: transactions by decade, payments by month
		$this->assertSame('20261101-20261110', $period('monthly', $t, $day(2026, 11, 1)));
		$this->assertSame('20261111-20261120', $period('monthly', $t, $day(2026, 11, 16)));
		$this->assertSame('20280221-20280229', $period('monthly', $t, $day(2028, 2, 25)));
		$this->assertSame('20261101-20261130', $period('monthly', $p, $day(2026, 11, 16)));
		// Réel normal trimestriel and simplifié: by month
		$this->assertSame('20261101-20261130', $period('quarterly', $t, $day(2026, 11, 16)));
		$this->assertSame('20261201-20261231', $period('simplified', $p, $day(2026, 12, 31)));
		// Franchise en base: by civil bimester
		$this->assertSame('20260301-20260430', $period('vat_exemption', $t, $day(2026, 4, 2)));
		$this->assertSame('20261101-20261231', $period('vat_exemption', $p, $day(2026, 11, 2)));
		// No regime in the setup: no period
		$this->assertNull($period('', $t, $day(2026, 11, 16)));
	}

	/**
	 * The sales of a day are summed per category and VAT option, split by rate; those out of the period are left out.
	 *
	 * @return void
	 */
	public function testAggregateTransactions()
	{
		$start = dol_mktime(0, 0, 0, 11, 11, 2026);
		$end = dol_mktime(23, 59, 59, 11, 20, 2026);
		$invoices = array(
			1 => $this->entry(dol_mktime(12, 0, 0, 11, 16, 2026), array('TLB1' => $this->transaction('2026-11-16', 'TLB1', array('20.00' => array('100.00', '20.00'), '5.50' => array('10.00', '0.55'))))),
			2 => $this->entry(dol_mktime(12, 0, 0, 11, 16, 2026), array('TLB1' => $this->transaction('2026-11-16', 'TLB1', array('20.00' => array('50.00', '10.00'))),
				'TPS1' => $this->transaction('2026-11-16', 'TPS1', array('20.00' => array('30.00', '6.00')), '72'))),
			3 => $this->entry(dol_mktime(12, 0, 0, 11, 21, 2026), array('TLB1' => $this->transaction('2026-11-21', 'TLB1', array('20.00' => array('999.00', '199.80'))))),
		);

		$rows = EInvoicingEReportingFlux10::aggregateTransactions($invoices, $start, $end);

		$this->assertSame(array('20261116|TLB1|', '20261116|TPS1|72'), array_keys($rows));
		$this->assertSame(2, $rows['20261116|TLB1|']['count']);
		$this->assertEqualsWithDelta(150.0, $rows['20261116|TLB1|']['rates']['20.00']['ht'], 0.001);
		$this->assertEqualsWithDelta(30.0, $rows['20261116|TLB1|']['rates']['20.00']['tva'], 0.001);
		$this->assertEqualsWithDelta(0.55, $rows['20261116|TLB1|']['rates']['5.50']['tva'], 0.001);
		$this->assertSame('72', $rows['20261116|TPS1|72']['duecode']);
	}

	/**
	 * The cash-ins of a day are summed per rate; a day and rate whose refunds exceed the cash-ins is left out.
	 *
	 * @return void
	 */
	public function testAggregatePayments()
	{
		$start = dol_mktime(0, 0, 0, 11, 1, 2026);
		$end = dol_mktime(23, 59, 59, 11, 30, 2026);
		$payment = function ($day, $subtotals) {
			$list = array();
			foreach ($subtotals as $rate => $amount) {
				$list[] = array('tax_percent' => $rate, 'amount' => $amount, 'currency_code' => 'EUR');
			}
			return array('ref' => 'P' . $day, 'date' => dol_mktime(12, 0, 0, 11, $day, 2026), 'payment' => array('date' => sprintf('2026-11-%02d', $day), 'subtotals' => $list));
		};
		$payments = array(
			1 => $payment(5, array('20.00' => '120.00', '10.00' => '11.00')),
			2 => $payment(5, array('20.00' => '60.00')),
			3 => $payment(6, array('20.00' => '-30.00')),
			4 => array('ref' => 'P4', 'date' => dol_mktime(12, 0, 0, 12, 1, 2026), 'payment' => array('date' => '2026-12-01', 'subtotals' => array(array('tax_percent' => '20.00', 'amount' => '5.00', 'currency_code' => 'EUR')))),
			5 => array('ref' => 'P5', 'date' => dol_mktime(12, 0, 0, 11, 7, 2026), 'payment' => null),
		);
		$refused = array();

		$rows = EInvoicingEReportingFlux10::aggregatePayments($payments, $start, $end, $refused);

		$this->assertSame(array('20261105'), array_column($rows, 'date'));
		$day = reset($rows);
		$this->assertEqualsWithDelta(180.0, $day['rates']['20.00'], 0.001);
		$this->assertEqualsWithDelta(11.0, $day['rates']['10.00'], 0.001);
		$this->assertSame(array('20261106 20.00%: -30.00'), $refused);
	}

	/**
	 * A transactions report (10.3) and a payments report (10.4) are valid against the DGFiP XSD.
	 *
	 * @return void
	 */
	public function testBuildIsValidAgainstXsd()
	{
		$start = dol_mktime(0, 0, 0, 11, 11, 2026);
		$end = dol_mktime(23, 59, 59, 11, 20, 2026);
		$rows = EInvoicingEReportingFlux10::aggregateTransactions(array(
			1 => $this->entry(dol_mktime(12, 0, 0, 11, 16, 2026), array('TLB1' => $this->transaction('2026-11-16', 'TLB1', array('20.00' => array('100.00', '20.00'), '5.50' => array('-10.00', '-0.55'))))),
		), $start, $end);

		$xml = EInvoicingEReportingFlux10::build(EInvoicingEReportingFlux10::KIND_TRANSACTION, $rows, $start, $end, $this->header());

		$this->assertSame(array(), EInvoicingEReportingFlux10::validate($xml));
		$dom = new DOMDocument();
		$dom->loadXML($xml);
		$xpath = new DOMXPath($dom);
		$this->assertSame('Report', $dom->documentElement->nodeName);
		$this->assertSame('20261111', $xpath->evaluate('string(/Report/TransactionsReport/ReportPeriod/StartDate)'));
		$this->assertSame('20261120', $xpath->evaluate('string(/Report/TransactionsReport/ReportPeriod/EndDate)'));
		$this->assertSame('0238', $xpath->evaluate('string(/Report/ReportDocument/Sender/Id/@schemeId)'));
		$this->assertSame('SE', $xpath->evaluate('string(/Report/ReportDocument/Issuer/RoleCode)'));
		$this->assertSame('90.00', $xpath->evaluate('string(/Report/TransactionsReport/Transactions/TaxExclusiveAmount)'));
		$this->assertSame('19.45', $xpath->evaluate('string(/Report/TransactionsReport/Transactions/TaxTotal)'));
		$this->assertSame('5.50', $xpath->evaluate('string(/Report/TransactionsReport/Transactions/TaxSubtotal[2]/TaxPercent)'));
		$this->assertSame('1', $xpath->evaluate('string(/Report/TransactionsReport/Transactions/TransactionsCount)'));

		$payments = array(array('ref' => 'P1', 'date' => dol_mktime(12, 0, 0, 11, 5, 2026), 'payment' => array('date' => '2026-11-05', 'subtotals' => array(array('tax_percent' => '20.00', 'amount' => '120.00', 'currency_code' => 'EUR')))));
		$monthStart = dol_mktime(0, 0, 0, 11, 1, 2026);
		$monthEnd = dol_mktime(23, 59, 59, 11, 30, 2026);
		$xml = EInvoicingEReportingFlux10::build(EInvoicingEReportingFlux10::KIND_PAYMENT, EInvoicingEReportingFlux10::aggregatePayments($payments, $monthStart, $monthEnd), $monthStart, $monthEnd, $this->header());

		$this->assertSame(array(), EInvoicingEReportingFlux10::validate($xml));
		$this->assertStringContainsString('<PaymentsReport>', $xml);
		$this->assertStringContainsString('<Amount>120.00</Amount>', $xml);
	}

	/**
	 * A file that does not follow the XSD is refused, with the reason.
	 *
	 * @return void
	 */
	public function testValidateRefusesAnInvalidFile()
	{
		$errors = EInvoicingEReportingFlux10::validate('<Report><ReportDocument><Id>x</Id></ReportDocument></Report>');

		$this->assertNotEmpty($errors);
		$this->assertStringContainsString('IssueDateTime', implode(' ', $errors));
	}

	/**
	 * The fingerprint changes with the data of the period, to tell when a corrective file is due.
	 *
	 * @return void
	 */
	public function testFingerprint()
	{
		$rows = array('20261105' => array('date' => '20261105', 'currency' => 'EUR', 'rates' => array('20.00' => 120.0)));
		$changed = $rows;
		$changed['20261105']['rates']['20.00'] = 121.0;

		$this->assertSame(EInvoicingEReportingFlux10::fingerprint($rows), EInvoicingEReportingFlux10::fingerprint($rows));
		$this->assertNotSame(EInvoicingEReportingFlux10::fingerprint($rows), EInvoicingEReportingFlux10::fingerprint($changed));
	}
}
