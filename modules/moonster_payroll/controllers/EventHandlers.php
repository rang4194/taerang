<?php

namespace Rhymix\Modules\Moonster_Payroll\Controllers;

class EventHandlers extends Base
{
	/**
	 * 사이트 메뉴 편집 '메뉴 추가' 목록에 급여 엑셀 변환을 보이게 함
	 */
	public function triggerModuleListInSitemap(&$obj)
	{
		$obj[] = 'moonster_payroll';
	}

	/**
	 * 휴대폰으로 QR 을 찍었는데 로그인 안 된 상태(moonster_qrlogin 승인 화면)면
	 * 라이믹스 기본 로그인(작은 화면) 대신 급여 페이지 로그인 화면으로 보냄. 로그인하면 승인 화면으로 돌아감.
	 * 시스템 메시지 스킨이 moonster_works(자체 'PC 로그인 요청' 카드)인 사이트는 건드리지 않음.
	 */
	public function triggerQrApproveLogin($handler)
	{
		if (\Context::get('act') !== 'dispMoonster_qrloginApprove' || \Rhymix\Framework\Session::getMemberSrl())
		{
			return;
		}
		$token = (string)\Context::get('t');
		if (!preg_match('/^[0-9a-f]{16,128}$/', $token))
		{
			return;
		}
		$message = \ModuleModel::getModuleConfig('message');
		if (($message->skin ?? '') === 'moonster_works')
		{
			return;
		}
		$args = new \stdClass;
		$args->module = 'moonster_payroll';
		$output = executeQueryArray('moonster_payroll.getInstances', $args);
		$mid = '';
		foreach ($output->data ?: [] as $row)
		{
			$mid = (string)$row->mid;
		}
		if ($mid === '')
		{
			return;
		}
		header('Location: ' . getNotEncodedUrl('', 'mid', $mid, 'qr', $token), true, 302);
		header('Cache-Control: no-store, private');
		exit;
	}

	/**
	 * QR 승인 화면 주소 (토큰 모양만 확인. 실제 검사는 qrlogin 모듈이 함)
	 */
	public static function qrApproveUrl(string $token): string
	{
		if (!preg_match('/^[0-9a-f]{16,128}$/', $token))
		{
			return '';
		}
		return getNotEncodedUrl('', 'module', 'moonster_qrlogin', 'act', 'dispMoonster_qrloginApprove', 't', $token);
	}
}
