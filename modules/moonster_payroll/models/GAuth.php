<?php

namespace Rhymix\Modules\Moonster_Payroll\Models;

use Rhymix\Framework\Security;

/**
 * 회원 본인 구글 계정 연결 (0.17.1~ 시트 읽기[⟳ 시트 업데이트하기]와 관리자 마감 표시 모두 이 계정으로)
 *  - 구글 비밀번호는 받지 않음. 구글이 주는 갱신 토큰만 사이트 키로 암호화해 moonster_payroll_gauth 에 보관
 *  - 권한: 이메일 보기 + 스프레드시트 보기·수정
 */
class GAuth
{
	public const SCOPE = 'openid email https://www.googleapis.com/auth/spreadsheets';

	public static function ready(object $config): bool
	{
		return $config->oauth_client_id !== '' && $config->oauth_secret_enc !== '';
	}

	public static function secret(object $config): string
	{
		$v = $config->oauth_secret_enc !== '' ? Security::decrypt($config->oauth_secret_enc) : '';
		return is_string($v) ? $v : '';
	}

	public static function authUrl(object $config, string $redirect, string $state): string
	{
		return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
			'client_id' => $config->oauth_client_id,
			'redirect_uri' => $redirect,
			'response_type' => 'code',
			'scope' => self::SCOPE,
			'access_type' => 'offline',
			'prompt' => 'consent select_account',
			'include_granted_scopes' => 'true',
			'state' => $state,
		]);
	}

	/**
	 * 돌아온 code → 갱신 토큰 저장
	 * @throws \Exception
	 */
	public static function connect(object $config, int $member_srl, string $code, string $redirect): string
	{
		$res = Sheet::_http('POST', 'https://oauth2.googleapis.com/token', http_build_query([
			'code' => $code,
			'client_id' => $config->oauth_client_id,
			'client_secret' => self::secret($config),
			'redirect_uri' => $redirect,
			'grant_type' => 'authorization_code',
		]), ['Content-Type: application/x-www-form-urlencoded']);
		$json = json_decode($res['body'], true) ?: [];
		if ($res['status'] !== 200 || empty($json['refresh_token']))
		{
			throw new \Exception('구글 계정을 연결하지 못했습니다: ' . ($json['error_description'] ?? $json['error'] ?? ('HTTP ' . $res['status'])) . (empty($json['refresh_token']) && $res['status'] === 200 ? ' (갱신 토큰 없음 · 구글 계정 설정 › 보안 › 타사 앱 액세스에서 이 앱을 지우고 다시 연결해 주세요)' : ''));
		}
		$email = '';
		if (!empty($json['id_token']))
		{
			$parts = explode('.', (string)$json['id_token']);
			$payload = json_decode((string)base64_decode(strtr($parts[1] ?? '', '-_', '+/')), true);
			$email = (string)($payload['email'] ?? '');
		}
		if (!preg_match('#spreadsheets#', (string)($json['scope'] ?? '')))
		{
			throw new \Exception('시트 수정 허용에 체크하지 않아 연결하지 않았습니다. 다시 연결하면서 "Google 스프레드시트 보기·수정"을 허용해 주세요.');
		}
		self::disconnect($member_srl, false);
		Db::rxExec('INSERT INTO moonster_payroll_gauth (member_srl, email, token_enc, connected, last_used) VALUES (?, ?, ?, ?, ?)', [
			$member_srl, mb_substr($email, 0, 250), Security::encrypt((string)$json['refresh_token']), date('YmdHis'), '',
		]);
		return $email;
	}

	public static function get(int $member_srl): ?object
	{
		if (!$member_srl || !Db::rxReady())
		{
			return null;
		}
		return Db::rxOne('SELECT member_srl, email, connected, last_used FROM moonster_payroll_gauth WHERE member_srl = ?', [$member_srl]);
	}

	/**
	 * 연결 현황 (관리자): 회원 이름과 함께
	 */
	public static function all(): array
	{
		if (!Db::rxReady())
		{
			return [];
		}
		return Db::rxAll('SELECT g.member_srl, g.email, g.connected, g.last_used, m.nick_name, m.user_id FROM moonster_payroll_gauth AS g LEFT JOIN member AS m ON m.member_srl = g.member_srl ORDER BY g.connected DESC');
	}

	public static function disconnect(int $member_srl, bool $revoke = true): void
	{
		$row = Db::rxOne('SELECT token_enc FROM moonster_payroll_gauth WHERE member_srl = ?', [$member_srl]);
		if ($row && $revoke)
		{
			$token = Security::decrypt((string)$row->token_enc);
			if (is_string($token) && $token !== '')
			{
				try
				{
					Sheet::_http('POST', 'https://oauth2.googleapis.com/revoke', http_build_query(['token' => $token]), ['Content-Type: application/x-www-form-urlencoded']);
				}
				catch (\Exception $e)
				{
					// 구글 쪽 취소가 안 돼도 사이트에서는 지움
				}
			}
		}
		Db::rxExec('DELETE FROM moonster_payroll_gauth WHERE member_srl = ?', [$member_srl]);
	}

	/**
	 * 쓸 때마다 새 액세스 토큰
	 * @throws \Exception
	 */
	public static function accessToken(object $config, int $member_srl): array
	{
		$row = Db::rxOne('SELECT email, token_enc FROM moonster_payroll_gauth WHERE member_srl = ?', [$member_srl]);
		if (!$row)
		{
			throw new \Exception('먼저 내 구글 계정을 연결해 주세요.');
		}
		$refresh = Security::decrypt((string)$row->token_enc);
		if (!is_string($refresh) || $refresh === '')
		{
			throw new \Exception('저장된 구글 연결을 풀지 못했습니다. 내 구글 계정에서 다시 연결해 주세요.');
		}
		$res = Sheet::_http('POST', 'https://oauth2.googleapis.com/token', http_build_query([
			'client_id' => $config->oauth_client_id,
			'client_secret' => self::secret($config),
			'refresh_token' => $refresh,
			'grant_type' => 'refresh_token',
		]), ['Content-Type: application/x-www-form-urlencoded']);
		$json = json_decode($res['body'], true) ?: [];
		if ($res['status'] !== 200 || empty($json['access_token']))
		{
			throw new \Exception('구글 연결이 끊겼습니다 (' . ($json['error'] ?? ('HTTP ' . $res['status'])) . '). 내 구글 계정에서 다시 연결해 주세요.');
		}
		Db::rxExec('UPDATE moonster_payroll_gauth SET last_used = ? WHERE member_srl = ?', [date('YmdHis'), $member_srl]);
		return ['token' => (string)$json['access_token'], 'email' => (string)$row->email];
	}
}
