<?php

namespace Rhymix\Modules\Moonster_Payroll\Models;

/**
 * 모듈 설정 (관리자 화면 또는 페이지 [설정] 아이콘)
 *  - sheet_id  : 구글 시트 ID (주소의 /d/ 와 /edit 사이)
 *  - sheet_tab : 탭 이름. {Y} 는 지급 연도로 바뀜 (예: {Y} → 2026)
 *  - (0.17.1) 서비스 계정 키는 없앰. 시트는 회원 본인 구글 계정으로 읽음 (key_* 는 설정을 저장할 때 지움)
 *  - keep_hours : 올린 파일·결과를 마지막 작업 후 몇 시간 뒤 지울지 (KEEP_CHOICES 중, 기본 24)
 *  - use_signup : Y 면 이 모듈 로그인 화면에 '회원가입' 링크 (사이트 회원가입이 켜져 있을 때만)
 *  - manager_groups : 이 그룹 회원은 매니저(모든 급여 변환 페이지 사용). 최고관리자·페이지 '관리' 권한은 그대로 허용
 *  - admin_groups : 이 그룹 회원은 관리자(시트 마감 표시, 구글 계정 연결 현황, 설정). 최고관리자는 늘 관리자
 *  - oauth_client_id / oauth_secret_enc : 구글 OAuth 클라이언트 (회원 본인 구글 계정으로 시트 읽기·마감 표시)
 *  - biz_day_prev / biz_day_cur : 사업소득 지급일 (파일에 날짜가 없을 때, 전달 귀속분 / 그 달 귀속분)
 */
class Config
{
	public const KEEP_CHOICES = [1, 3, 6, 12, 24, 48, 72, 168];

	public static function get(): object
	{
		$config = \ModuleModel::getModuleConfig('moonster_payroll') ?: new \stdClass;
		$config->sheet_id = trim((string)($config->sheet_id ?? ''));
		$config->sheet_tab = trim((string)($config->sheet_tab ?? '')) ?: '{Y}';
		// 0.17.1: 예전 서비스 계정 키는 쓰지 않음 → 다음 저장 때 설정에서 빠짐
		foreach (['key_path', 'key_enc', 'key_email', 'key_saved'] as $k)
		{
			unset($config->$k);
		}
		$config->manager_groups = array_values(array_unique(array_filter(array_map('intval', (array)($config->manager_groups ?? [])))));
		$config->keep_hours = in_array((int)($config->keep_hours ?? 0), self::KEEP_CHOICES, true) ? (int)$config->keep_hours : 24;
		$config->use_signup = ($config->use_signup ?? 'N') === 'Y' ? 'Y' : 'N';
		// 관리자 그룹: 시트 마감 표시·구글 계정 연결 현황·설정 (최고관리자는 늘)
		$config->admin_groups = array_values(array_unique(array_filter(array_map('intval', (array)($config->admin_groups ?? [])))));
		// 구글 OAuth 클라이언트 (회원 본인 계정으로 시트 고치기)
		$config->oauth_client_id = trim((string)($config->oauth_client_id ?? ''));
		$config->oauth_secret_enc = (string)($config->oauth_secret_enc ?? '');
		// 사업소득 지급일 규칙 (파일에 날짜가 없을 때): 전달 귀속분 / 그 달 귀속분
		$config->biz_day_prev = max(1, min(31, (int)($config->biz_day_prev ?? 5) ?: 5));
		$config->biz_day_cur = max(1, min(31, (int)($config->biz_day_cur ?? 25) ?: 25));
		return $config;
	}

	public static function save(object $config): \BaseObject
	{
		return getController('module')->insertModuleConfig('moonster_payroll', $config);
	}

	public static function isReady(object $config): bool
	{
		return $config->sheet_id !== '';
	}

	/**
	 * 설정 폼 반영 (관리자·페이지 설정 공통)
	 * @return string 오류 글자 ('' = 성공)
	 */
	public static function applyForm(object $config, array $in): string
	{
		$sheet_id = trim((string)($in['sheet_id'] ?? ''));
		if (preg_match('#/spreadsheets/d/([a-zA-Z0-9_-]+)#', $sheet_id, $m))
		{
			$sheet_id = $m[1];
		}
		$config->sheet_id = preg_replace('/[^a-zA-Z0-9_-]/', '', $sheet_id);
		$config->sheet_tab = trim(mb_substr((string)($in['sheet_tab'] ?? ''), 0, 50)) ?: '{Y}';
		return '';
	}

	/**
	 * 지급 연도에 맞춘 탭 이름
	 */
	public static function tabFor(object $config, string $ym_pay): string
	{
		return str_replace('{Y}', substr($ym_pay, 0, 4), $config->sheet_tab);
	}
}
