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
 *      \file       test/phpunit/EReportingB2BIntTest.php
 *      \ingroup    test
 *      \brief      PHPUnit test for the e-reporting of the sales to foreign companies, flux 10.1 / 10.2 (issue #1255).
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
require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';
dol_include_once('einvoicing/class/utils/EReporting.class.php');
dol_include_once('einvoicing/class/utils/EReportingB2BInt.class.php');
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
class EReportingB2BIntTest extends CommonClassTest
{
	/**
	 * A thirdparty of a country, with or without a VAT number.
	 *
	 * @param string	$country	Country code
	 * @param string	$vat		Intra-community VAT number
	 * @param string	$name		Name
	 * @return Societe
	 */
	private function thirdparty($country, $vat, $name = 'Acme Corporation International')
	{
		global $db;

		$thirdparty = new Societe($db);
		$thirdparty->name = $name;
		$thirdparty->country_code = $country;
		$thirdparty->tva_intra = $vat;
		$thirdparty->tva_assuj = 1;

		return $thirdparty;
	}

	/**
	 * Only the rates of rule G1.24 are French rates, whatever their form.
	 *
	 * @return void
	 */
	public function testIsFrenchVatRate()
	{
		$this->assertTrue(EInvoicingEReportingB2BInt::isFrenchVatRate('20.000'));
		$this->assertTrue(EInvoicingEReportingB2BInt::isFrenchVatRate(5.5));
		$this->assertTrue(EInvoicingEReportingB2BInt::isFrenchVatRate('0'));
		$this->assertFalse(EInvoicingEReportingB2BInt::isFrenchVatRate('21'));
		$this->assertFalse(EInvoicingEReportingB2BInt::isFrenchVatRate('19'));
	}

	/**
	 * The buyer is identified as rule G2.19 says: VAT number in the EU, country and name outside.
	 *
	 * @return void
	 */
	public function testBuyerIdentifier()
	{
		$this->assertSame(array('scheme' => '0223', 'id' => 'BE0123456789'), EInvoicingEReportingB2BInt::buyerIdentifier($this->thirdparty('BE', 'BE 0123 456 789')));
		$this->assertNull(EInvoicingEReportingB2BInt::buyerIdentifier($this->thirdparty('DE', '')));
		$this->assertSame(array('scheme' => '0227', 'id' => 'USAcme Corporation'), EInvoicingEReportingB2BInt::buyerIdentifier($this->thirdparty('US', '')));
	}

	/**
	 * A line at a foreign rate, or with no VAT, sold abroad is not subject to French VAT (TNT1).
	 *
	 * @return void
	 */
	public function testLineCategory()
	{
		global $db;

		$line = new FactureLigne($db);
		$line->product_type = 0;
		$line->tva_tx = '21';
		$this->assertSame('TNT1', EInvoicingEReporting::lineCategory($line, 'BE'));
		$line->tva_tx = '20';
		$this->assertSame('TLB1', EInvoicingEReporting::lineCategory($line, 'MC'));
		$line->product_type = 1;
		$line->tva_tx = '0';
		$this->assertSame('TNT1', EInvoicingEReporting::lineCategory($line, 'US'));
		$this->assertSame('TPS1', EInvoicingEReporting::lineCategory($line, 'FR'));
	}

	/**
	 * An invoice (10.1) and a cash-in (10.2) to a foreign company are valid against the DGFiP XSD, before the
	 * B2C data, with the depositor as Sender and the electronic address of the company in the Issuer.
	 *
	 * @return void
	 */
	public function testBuildWithB2BIntIsValidAgainstXsd()
	{
		$start = dol_mktime(0, 0, 0, 11, 1, 2026);
		$end = dol_mktime(23, 59, 59, 11, 30, 2026);
		$header = array('id' => '01a283b2-d314-7f03-a960-995e34677a25', 'typecode' => 'IN', 'datetime' => dol_mktime(8, 0, 0, 12, 1, 2026),
			'sender_id' => '315143296', 'sender_name' => 'My company', 'sender_scheme' => '0002', 'sender_role' => 'SE',
			'issuer_id' => '315143296', 'issuer_name' => 'My company', 'issuer_uri' => '315143296_ER');
		$invoice = array('id' => 'FA2611-0001', 'date' => '20261116', 'typecode' => '381', 'currency' => 'EUR', 'duedate' => '', 'duecode' => '',
			'process' => 'B1', 'references' => array(array('id' => 'FA2610-0007', 'date' => '20261020')),
			'seller' => array('id' => '315143296', 'vat' => 'FR23315143296', 'country' => 'FR'),
			'buyer' => array('scheme' => '0223', 'id' => 'BE0123456789', 'vat' => 'BE0123456789', 'country' => 'BE'),
			'total_ht' => 100.0, 'total_tva_eur' => 0.0,
			'subtotals' => array(array('code' => 'K', 'rate' => '0', 'reason' => 'Intra-community supply', 'reasoncode' => 'VATEX-EU-IC', 'base' => 100.0, 'tax' => 0.0)));

		$xml = EInvoicingEReportingFlux10::build(EInvoicingEReportingFlux10::KIND_TRANSACTION, array(), $start, $end, $header, array(7 => $invoice));

		$this->assertSame(array(), EInvoicingEReportingFlux10::validate($xml));
		$dom = new DOMDocument();
		$dom->loadXML($xml);
		$xpath = new DOMXPath($dom);
		$this->assertSame('0002', $xpath->evaluate('string(/Report/ReportDocument/Sender/Id/@schemeId)'));
		$this->assertSame('SE', $xpath->evaluate('string(/Report/ReportDocument/Sender/RoleCode)'));
		$this->assertSame('315143296_ER', $xpath->evaluate('string(/Report/ReportDocument/Issuer/URIUniversalCommunication/URIID)'));
		$this->assertSame('0223', $xpath->evaluate('string(/Report/TransactionsReport/Invoice/Buyer/CompanyId/@schemeId)'));
		$this->assertSame('FA2610-0007', $xpath->evaluate('string(/Report/TransactionsReport/Invoice/ReferencedDocument/ID)'));

		$payment = array('invoiceid' => 'FA2611-0002', 'invoicedate' => '20261102', 'date' => '20261120', 'timestamp' => dol_mktime(12, 0, 0, 11, 20, 2026),
			'subtotals' => array(array('tax_percent' => '20.00', 'amount' => '120.00', 'currency_code' => 'EUR')));
		$xml = EInvoicingEReportingFlux10::build(EInvoicingEReportingFlux10::KIND_PAYMENT, array(), $start, $end, $header, array(9 => $payment));

		$this->assertSame(array(), EInvoicingEReportingFlux10::validate($xml));
		$this->assertStringContainsString('<InvoiceID>FA2611-0002</InvoiceID>', $xml);
	}

	/**
	 * A period without B2B international entry keeps the fingerprint it had: no corrective for the periods sent.
	 *
	 * @return void
	 */
	public function testFingerprintUnchangedWithoutB2BInt()
	{
		$rows = array('k' => array('a' => 1));
		$this->assertSame(EInvoicingEReportingFlux10::fingerprint($rows), hash('sha256', (string) json_encode($rows)));
		$this->assertNotSame(EInvoicingEReportingFlux10::fingerprint($rows), EInvoicingEReportingFlux10::fingerprint($rows, array(1 => array('id' => 'x'))));
	}
}
