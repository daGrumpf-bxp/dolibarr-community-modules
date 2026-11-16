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
 */

/**
 *   	\file       ereporting.php
 *		\ingroup    einvoicing
 *		\brief      E-reporting: send to the Approved Platform the sales that are not e-invoiced, and their cash-ins.
 *
 *		The platform aggregates what it receives per period and sends the flux 10 to the tax
 *		administration, on the schedule of the VAT regime it holds for the company.
 */

// Load Dolibarr environment
$res = 0;
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) { // @phpstan-ignore booleanNot.alwaysTrue
	$res = @include $_SERVER["CONTEXT_DOCUMENT_ROOT"]."/main.inc.php";
}
$tmp = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME'];
$tmp2 = realpath(__FILE__);
$i = strlen($tmp) - 1;
$j = strlen($tmp2) - 1;
while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) {
	$i--;
	$j--;
}
if (!$res && $i > 0 && file_exists(substr($tmp, 0, ($i + 1))."/main.inc.php")) {
	$res = @include substr($tmp, 0, ($i + 1))."/main.inc.php";
}
if (!$res && $i > 0 && file_exists(dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php")) {
	$res = @include dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php";
}
if (!$res && file_exists("../main.inc.php")) {
	$res = @include "../main.inc.php";
}
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}
/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */
include_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php'; // @phpstan-ignore includeOnce.fileNotFound
include_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php'; // @phpstan-ignore includeOnce.fileNotFound
dol_include_once('/einvoicing/class/utils/EReporting.class.php');
dol_include_once('/einvoicing/class/providers/PDPProviderManager.class.php');

$langs->loadLangs(array("einvoicing@einvoicing", "admin", "bills", "compta", "companies"));

$action = GETPOST('action', 'aZ09');

// Period: the current month by default
$now = dol_getdate(dol_now());
$dateStart = dol_mktime(0, 0, 0, GETPOSTINT('date_startmonth'), GETPOSTINT('date_startday'), GETPOSTINT('date_startyear'));
$dateEnd = dol_mktime(23, 59, 59, GETPOSTINT('date_endmonth'), GETPOSTINT('date_endday'), GETPOSTINT('date_endyear'));
if (empty($dateStart)) {
	$dateStart = dol_get_first_day($now['year'], $now['mon']);
}
if (empty($dateEnd)) {
	$dateEnd = dol_get_last_day($now['year'], $now['mon']);
}
$previewDate = GETPOST('preview_date', 'alphanohtml');
$previewKind = (GETPOST('preview_kind', 'aZ09') === 'payment') ? 'payment' : 'transaction';

$permissiontoread = $user->hasRight('einvoicing', 'read');
$permissiontowrite = $user->hasRight('einvoicing', 'write');
if (!isModEnabled('einvoicing') || getDolGlobalString('EINVOICING_ONLY_GENERATE')) {
	accessforbidden('Module not enabled');
}
if (!$permissiontoread) {
	accessforbidden();
}

$PDPManager = new PDPProviderManager($db);
$provider = $PDPManager->getProvider(getDolGlobalString('EINVOICING_PDP'));
$supported = is_object($provider) && $provider->supportsEReporting();
$ereporting = new EInvoicingEReporting($db);
$setupRegime = EInvoicingEReporting::getVatRegimeFromSetup();
$periodParams = 'date_startday='.dol_print_date($dateStart, '%d').'&date_startmonth='.dol_print_date($dateStart, '%m').'&date_startyear='.dol_print_date($dateStart, '%Y');
$periodParams .= '&date_endday='.dol_print_date($dateEnd, '%d').'&date_endmonth='.dol_print_date($dateEnd, '%m').'&date_endyear='.dol_print_date($dateEnd, '%Y');


/*
 * Actions
 */

if ($supported && $permissiontowrite && $action == 'setregime') {
	$response = $provider->eReportingSetVatRegime($setupRegime['regime'], $setupRegime['ondebits']);
	if ((int) $response['status_code'] === 200) {
		setEventMessages($langs->trans('EReportingVatRegimeUpdated'), null);
	} else {
		setEventMessages($langs->trans(EInvoicingEReporting::responseMessage($response)), null, 'errors');
	}
	header('Location: '.$_SERVER['PHP_SELF'].'?'.$periodParams);
	exit;
}

if ($supported && $permissiontowrite && $action == 'send') {
	$collected = $ereporting->collect($dateStart, $dateEnd);
	$nbTransactions = 0;
	$nbPayments = 0;
	if ($collected !== false) {
		foreach ($collected['invoices'] as $entry) {
			$nbTransactions += max(0, $ereporting->sendInvoice($provider, $entry));
		}
		foreach ($collected['payments'] as $paymentId => $entry) {
			$nbPayments += max(0, $ereporting->sendPayment($provider, $paymentId, $entry));
		}
	}
	setEventMessages($langs->trans('EReportingSent', $nbTransactions, $nbPayments), null);
	if (!empty($ereporting->errors)) {
		setEventMessages('', $ereporting->errors, 'errors');
	}
	header('Location: '.$_SERVER['PHP_SELF'].'?'.$periodParams);
	exit;
}


/*
 * View
 */

$form = new Form($db);

llxHeader('', $langs->trans('EReporting'), '', '', 0, 0, '', '', '', 'mod-einvoicing page-ereporting');

print load_fiche_titre($langs->trans('EReporting'), '', 'einvoicing.png@einvoicing');
print '<span class="opacitymedium">'.$langs->trans('EReportingHelp').'</span><br><br>';

if (!$supported) {
	print info_admin($langs->trans('EReportingNotSupportedByAP'));
	llxFooter();
	$db->close();
	exit;
}

// VAT regime: the one of the setup, and the one the platform schedules the reports by
$regimeLabels = array('monthly' => 'EReportingRegimeMonthly', 'quarterly' => 'EReportingRegimeQuarterly', 'simplified' => 'EReportingRegimeSimplified', 'vat_exemption' => 'EReportingRegimeExemption');
$company = $provider->eReportingGetCompany();
$apRegime = ((int) $company['status_code'] === 200 && is_array($company['response'])) ? (string) ($company['response']['vat_regime'] ?? '') : '';
$apOnDebits = ((int) $company['status_code'] === 200 && is_array($company['response'])) ? !empty($company['response']['has_vat_on_debits']) : false;

print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans('EReportingVatRegime').'</td><td>'.$langs->trans('EReportingInSetup').'</td><td>'.$langs->trans('EReportingOnAP').'</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('EReportingVatRegime').'</td>';
print '<td>'.($setupRegime['regime'] !== '' ? $langs->trans($regimeLabels[$setupRegime['regime']]) : '<span class="error">'.$langs->trans('EReportingVatRegimeMissing').'</span>').'</td>';
print '<td>'.($apRegime !== '' ? $langs->trans($regimeLabels[$apRegime] ?? $apRegime) : '<span class="error">'.$langs->trans('EReportingVatRegimeNotSet').'</span>').'</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('EReportingVatOnDebits').'</td><td>'.yn($setupRegime['ondebits']).'</td><td>'.yn($apOnDebits).'</td></tr>';
print '</table></div>';
if ($setupRegime['regime'] !== '' && ($setupRegime['regime'] !== $apRegime || $setupRegime['ondebits'] !== $apOnDebits)) {
	print '<div class="right"><a class="butAction'.($permissiontowrite ? '' : 'Refused classfortooltip').'" href="'.($permissiontowrite ? $_SERVER['PHP_SELF'].'?action=setregime&token='.newToken().'&'.$periodParams : '#').'">'.$langs->trans('EReportingVatRegimeSend').'</a></div>';
}
print '<br>';

// Period
print '<form method="GET" action="'.$_SERVER['PHP_SELF'].'">';
print $langs->trans('Period').' : '.$form->selectDate($dateStart, 'date_start', 0, 0, 0, '', 1, 0).' - '.$form->selectDate($dateEnd, 'date_end', 0, 0, 0, '', 1, 0);
print ' <input type="submit" class="button small" value="'.dol_escape_htmltag($langs->trans('Refresh')).'">';
print '</form><br>';

$collected = $ereporting->collect($dateStart, $dateEnd);
if ($collected === false) {
	setEventMessages('', $ereporting->errors, 'errors');
	$collected = array('invoices' => array(), 'payments' => array(), 'b2bint' => array());
}

// B2C sales
$toSend = 0;
print load_fiche_titre($langs->trans('EReportingB2CTransactions'), '', '');
print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans('Invoice').'</td><td>'.$langs->trans('Date').'</td><td>'.$langs->trans('Customer').'</td><td>'.$langs->trans('EReportingCategory').'</td>';
print '<td class="right">'.$langs->trans('AmountHT').'</td><td class="right">'.$langs->trans('AmountVAT').'</td><td>'.$langs->trans('Status').'</td></tr>';
foreach ($collected['invoices'] as $entry) {
	foreach ($entry['transactions'] as $category => $transaction) {
		$sentId = $entry['sent'][$category] ?? 0;
		$toSend += empty($sentId) ? 1 : 0;
		print '<tr class="oddeven"><td>'.$entry['invoice']->getNomUrl(1).'</td><td>'.dol_print_date($entry['invoice']->date, 'day').'</td>';
		print '<td>'.$entry['invoice']->thirdparty->getNomUrl(1).'</td><td>'.$category.'</td>';
		print '<td class="right">'.price($transaction['tax_exclusive_amount']).'</td><td class="right">'.price($transaction['tax_total']).'</td>';
		print '<td>'.(!empty($sentId) ? dolGetBadge($langs->trans('EReportingSentId', $sentId), '', 'status4') : dolGetBadge($langs->trans('EReportingToSend'), '', 'status1')).'</td></tr>';
	}
}
if (empty($collected['invoices'])) {
	print '<tr class="oddeven"><td colspan="7"><span class="opacitymedium">'.$langs->trans('None').'</span></td></tr>';
}
print '</table></div><br>';

// Cash-ins of the B2C sales whose VAT is due on collection
print load_fiche_titre($langs->trans('EReportingB2CPayments'), '', '');
print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans('Payment').'</td><td>'.$langs->trans('Date').'</td><td>'.$langs->trans('Invoices').'</td><td class="right">'.$langs->trans('EReportingAmountReported').'</td><td>'.$langs->trans('Status').'</td></tr>';
foreach ($collected['payments'] as $entry) {
	if (empty($entry['payment'])) {
		continue;
	}
	$reported = 0.0;
	foreach ($entry['payment']['subtotals'] as $subtotal) {
		$reported += (float) $subtotal['amount'];
	}
	$refs = array();
	foreach ($entry['allocations'] as $allocation) {
		$refs[] = $allocation['invoice']->getNomUrl(0);
	}
	$toSend += empty($entry['sent']) ? 1 : 0;
	print '<tr class="oddeven"><td>'.dol_escape_htmltag($entry['ref']).'</td><td>'.dol_print_date($entry['date'], 'day').'</td><td>'.implode(', ', $refs).'</td>';
	print '<td class="right">'.price($reported).'</td>';
	print '<td>'.(!empty($entry['sent']) ? dolGetBadge($langs->trans('EReportingSentId', $entry['sent']), '', 'status4') : dolGetBadge($langs->trans('EReportingToSend'), '', 'status1')).'</td></tr>';
}
if (empty($collected['payments'])) {
	print '<tr class="oddeven"><td colspan="5"><span class="opacitymedium">'.$langs->trans('None').'</span></td></tr>';
}
print '</table></div>';

if ($setupRegime['regime'] !== '' && $setupRegime['regime'] === $apRegime && $toSend > 0) {
	print '<div class="right"><a class="butAction'.($permissiontowrite ? '' : 'Refused classfortooltip').'" href="'.($permissiontowrite ? $_SERVER['PHP_SELF'].'?action=send&token='.newToken().'&'.$periodParams : '#').'">'.$langs->trans('EReportingSendAll', $toSend).'</a></div>';
} elseif ($toSend > 0) {
	print '<div class="right"><span class="butActionRefused classfortooltip" title="'.dol_escape_htmltag($langs->trans('EReportingSetRegimeFirst')).'">'.$langs->trans('EReportingSendAll', $toSend).'</span></div>';
}
print '<br>';

// Sales to foreign companies: B2B international e-reporting, not handled yet
if (!empty($collected['b2bint'])) {
	$refs = array();
	foreach ($collected['b2bint'] as $invoice) {
		$refs[] = $invoice->getNomUrl(1);
	}
	print info_admin($langs->trans('EReportingB2BIntNotYet', count($refs)).' '.implode(', ', $refs), 0, 0, 'warning');
	print '<br>';
}

// What the platform will send for a period, and what it has already sent
print load_fiche_titre($langs->trans('EReportingPreview'), '', '');
print '<form method="GET" action="'.$_SERVER['PHP_SELF'].'">';
print '<input type="hidden" name="date_startday" value="'.dol_print_date($dateStart, '%d').'"><input type="hidden" name="date_startmonth" value="'.dol_print_date($dateStart, '%m').'"><input type="hidden" name="date_startyear" value="'.dol_print_date($dateStart, '%Y').'">';
print '<input type="hidden" name="date_endday" value="'.dol_print_date($dateEnd, '%d').'"><input type="hidden" name="date_endmonth" value="'.dol_print_date($dateEnd, '%m').'"><input type="hidden" name="date_endyear" value="'.dol_print_date($dateEnd, '%Y').'">';
print '<input type="date" name="preview_date" value="'.dol_escape_htmltag($previewDate !== '' ? $previewDate : dol_print_date(dol_now(), '%Y-%m-%d')).'"> ';
print $form->selectarray('preview_kind', array('transaction' => $langs->trans('EReportingKindTransaction'), 'payment' => $langs->trans('EReportingKindPayment')), $previewKind);
print ' <input type="submit" class="button small" value="'.dol_escape_htmltag($langs->trans('EReportingShowPreview')).'">';
print '</form>';
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $previewDate)) {
	$preview = $provider->eReportingPreview($previewDate, $previewKind);
	if ((int) $preview['status_code'] === 200) {
		print '<pre class="small">'.dol_escape_htmltag(trim((string) $preview['response']) !== '' ? (string) $preview['response'] : $langs->trans('EReportingPreviewEmpty')).'</pre>';
	} else {
		print '<div class="error">'.dol_escape_htmltag(EInvoicingEReporting::responseMessage($preview)).'</div>';
	}
}
print '<br>';

$list = $provider->eReportingList();
print load_fiche_titre($langs->trans('EReportingSentToAdministration'), '', '');
print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans('Ref').'</td><td>'.$langs->trans('EReportingKind').'</td><td>'.$langs->trans('Period').'</td><td>'.$langs->trans('Status').'</td></tr>';
$reports = ((int) $list['status_code'] === 200 && is_array($list['response'])) ? (array) ($list['response']['data'] ?? array()) : array();
foreach ($reports as $report) {
	$lastEvent = end($report['events']);
	print '<tr class="oddeven"><td>'.(int) $report['id'].'</td><td>'.dol_escape_htmltag($report['kind']).'</td>';
	print '<td>'.dol_escape_htmltag($report['start_period'].' - '.$report['end_period']).'</td><td>'.dol_escape_htmltag(is_array($lastEvent) ? $lastEvent['status_code'] : '').'</td></tr>';
}
if (empty($reports)) {
	print '<tr class="oddeven"><td colspan="4"><span class="opacitymedium">'.$langs->trans('None').'</span></td></tr>';
}
print '</table></div>';

llxFooter();
$db->close();
