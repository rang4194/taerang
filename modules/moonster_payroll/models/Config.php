<?php

namespace Rhymix\Modules\Moonster_Payroll\Models;

use Rhymix\Framework\Security;

/**
 * 모듈 설정 (관리자 화면 또는 페이지 [설정] 아이콘)
 *  - sheet_id  : 구글 시트 ID (주소의 /d/ 와 /edit 사이)
 *  - sheet_tab : 탭 이름. {Y} 는 지급 연도로 바뀜 (예: {Y} → 2026)
 *  - key_enc   : 서비스 계정 키(JSON)를 사이트 암호화 키(files/config/config.php)로 암호화해 DB(모듈 설정)에 저장
 *  - key_email : 키의 client_email (화면 표시용, 비밀 아님)
 *  - key_path  : (예전 방식) 서버의 키 JSON 파일 절대 경로. key_enc 가 있으면 쓰지 않음
 *  - keep_hours : 올린 파일·결과를 마지막 작업 후 몇 시간 뒤 지울지 (KEEP_CHOICES 중, 기본 24)
 *  - use_signup : Y 면 이 모듈 로그인 화면에 '회원가입' 링크 (사이트 회원가입이 켜져 있을 때만)
 *  - manager_groups : 이 그룹 회원은 매니저(모든 급여 변환 페이지 사용). 최고관리자·페이지 '관리' 권한은 그대로 허용
 *  - admin_groups : 이 그룹 회원은 관리자(시트 마감 표시, 구글 계정 연결 현황, 설정). 최고관리자는 늘 관리자
 *  - oauth_client_id / oauth_secret_enc : 구글 OAuth 클라이언트 (회원 본인 구글 계정으로 시트에 마감 표시)
 *  - biz_day_prev / biz_day_cur : 사업소득 지급일 (파일에 날짜가 없을 때, 전달 귀속분 / 그 달 귀속분)
 * 키 내용은 화면에 다시 보여 주지 않는다 (바꾸기·지우기만).
 */
class Config
{
	public const KEEP_CHOICES = [1, 3, 6, 12, 24, 48, 72, 168];

	public static function get(): object
	{
		$config = \ModuleModel::getModuleConfig('moonster_payroll') ?: new \stdClass;
		$config->sheet_id = trim((string)($config->sheet_id ?? ''));
		$config->sheet_tab = trim((string)($config->sheet_tab ?? '')) ?: '{Y}';
		$config->key_path = trim((string)($config->key_path ?? ''));
		$config->key_enc = (string)($config->key_enc ?? '');
		$config->key_email = (string)($config->key_email ?? '');
		$config->key_saved = (int)($config->key_saved ?? 0);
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
		return $config->sheet_id !== '' && ($config->key_enc !== '' || $config->key_path !== '');
	}

	/**
	 * 키 JSON 배열 (DB 암호문 → 없으면 파일 경로)
	 */
	public static function keyData(object $config): array
	{
		if ($config->key_enc !== '')
		{
			$json = Security::decrypt($config->key_enc);
			if ($json === false || $json === null)
			{
				throw new \Exception('저장된 서비스 계정 키를 풀지 못했습니다. 사이트 암호화 키가 바뀌었으면 키를 다시 올려 주세요.');
			}
		}
		else
		{
			if ($config->key_path === '' || !is_readable($config->key_path))
			{
				throw new \Exception('서비스 계정 키가 없습니다. 설정에서 키 JSON 파일을 올려 주세요.');
			}
			$json = (string)file_get_contents($config->key_path);
		}
		$key = json_decode((string)$json, true);
		if (empty($key['client_email']) || empty($key['private_key']))
		{
			throw new \Exception('서비스 계정 키 형식이 맞지 않습니다 (client_email·private_key 없음).');
		}
		return $key;
	}

	/**
	 * 설정 폼 반영 (관리자·페이지 설정 공통)
	 *  - key_file: 올린 JSON 파일 / key_text: 붙여 넣은 JSON / key_remove=Y: 지우기
	 * @return string 오류 글자 ('' = 성공)
	 */
	public static function applyForm(object $config, array $in, ?array $file): string
	{
		$sheet_id = trim((string)($in['sheet_id'] ?? ''));
		if (preg_match('#/spreadsheets/d/([a-zA-Z0-9_-]+)#', $sheet_id, $m))
		{
			$sheet_id = $m[1];
		}
		$config->sheet_id = preg_replace('/[^a-zA-Z0-9_-]/', '', $sheet_id);
		$config->sheet_tab = trim(mb_substr((string)($in['sheet_tab'] ?? ''), 0, 50)) ?: '{Y}';
		if (array_key_exists('key_path', $in))
		{
			$config->key_path = trim(mb_substr((string)$in['key_path'], 0, 500));
		}

		$json = '';
		if ($file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file($file['tmp_name']))
		{
			if ($file['size'] > 20000)
			{
				return '키 파일이 너무 큽니다 (서비스 계정 키 JSON 은 보통 3KB 안팎).';
			}
			$json = (string)file_get_contents($file['tmp_name']);
			@unlink($file['tmp_name']);
		}
		elseif (trim((string)($in['key_text'] ?? '')) !== '')
		{
			$json = trim((string)$in['key_text']);
		}

		if ($json !== '')
		{
			$key = json_decode($json, true);
			if (!is_array($key) || ($key['type'] ?? '') !== 'service_account' || empty($key['client_email']) || empty($key['private_key']))
			{
				return '서비스 계정 키 JSON 이 아닙니다 (type=service_account, client_email, private_key 필요).';
			}
			if (!openssl_pkey_get_private($key['private_key']))
			{
				return '키 안의 private_key 를 읽을 수 없습니다.';
			}
			// 필요한 값만 남겨 암호화
			$keep = array_intersect_key($key, array_flip(['type', 'project_id', 'private_key_id', 'private_key', 'client_email', 'client_id', 'token_uri']));
			$config->key_enc = Security::encrypt(json_encode($keep, JSON_UNESCAPED_SLASHES));
			$config->key_email = (string)$key['client_email'];
			$config->key_saved = time();
		}
		elseif (($in['key_remove'] ?? '') === 'Y')
		{
			$config->key_enc = '';
			$config->key_email = '';
			$config->key_saved = 0;
		}
		return '';
	}

	/**
	 * 지급 연도에 맞춘 탭 이름
	 */
	public static function tabFor(object $config, string $ym_pay): string
	{
		return str_replace('{Y}', substr($ym_pay, 0, 4), $config->sheet_tab);
	}

	/**
	 * 키 파일이 사이트 폴더 안에 있으면 경고 (웹에서 열릴 수 있음)
	 */
	public static function keyInsideWebRoot(string $path): bool
	{
		$real = realpath($path);
		$base = realpath(\RX_BASEDIR);
		return $real && $base && strpos($real, $base) === 0;
	}
}
