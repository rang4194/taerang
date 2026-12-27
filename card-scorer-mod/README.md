# Card Scorer

Slay the Spire 2의 AI 모드 **AIow**가 계산한 승률을 구글 시트에 자동으로 기록하는 보조 모드입니다.
AIow의 코드나 모델 파일은 들어 있지 않습니다. AIow를 따로 구독해야 작동합니다.

- 선택할 때마다 내가 고른 것과 최선을 한 줄로 비교합니다. (전투 제외) 모든 선택지를 보는 표로도 바꿀 수 있습니다.
- 한 판이 탭 하나입니다. 탭 이름은 `PC이름 캐릭터 시간`이고, 이어하기를 해도 같은 탭에 적습니다.
- 모드는 원본 값만 보내고, 표 모양과 계산은 앱스크립트가 맡습니다. 그래서 바꾸고 싶을 때 앱스크립트만 고치면 됩니다.

## 설치

1. [Steam 창작마당](https://steamcommunity.com/sharedfiles/filedetails/?id=3856723951)에서 AIow를 구독합니다.
2. `CardScorer.dll`과 `CardScorer.json`을 게임 폴더의 `mods\CardScorer`에 넣고 게임을 켭니다.

이것만 하면 됩니다. 구글 로그인이나 앱스크립트 설정은 필요 없습니다.

### 기록이 가는 곳

**기본값은 모드 제작자의 구글 시트입니다.** 층을 넘어갈 때마다 자동으로 전송됩니다.

- 보내는 것: 캐릭터, 승천, 시작 시간, 판 시드, 층과 위치, 선택지와 승률, 내가 고른 것, 체력, 골드, 덱 장수, 유물 수
- PC 이름은 보내지 않습니다. 대신 `손님-123456` 같은 임의의 이름을 만들어 `문서\CardScorer\이름.txt`에 저장합니다. 이 파일을 고치면 다음 판부터 그 이름으로 기록됩니다.
- 보내기 싫을 때: `문서\CardScorer\sheet-link.txt`를 만들고 `보내지 않음`이라고 적으면 PC에만 저장합니다. 이번에 켠 동안만 끄려면 `Ctrl+Alt+F8`을 누릅니다.

### 내 시트에 기록하고 싶을 때

1. 구글 시트를 새로 만들고 `확장 프로그램 > Apps Script`에 [apps-script/Code.gs](apps-script/Code.gs)를 통째로 붙여넣습니다.
2. `KEY`를 나만 아는 긴 글자로 바꾸고 저장합니다.
3. `배포 > 새 배포 > 웹 앱`에서 실행 계정은 `나`, 액세스 권한은 `모든 사용자`로 배포합니다. 처음에는 구글이 권한 승인을 묻습니다. 주소를 복사합니다.
4. `문서\CardScorer` 폴더에 `sheet-link.txt`를 넣습니다. ([예시](sheet-link.example.txt))
   1줄 배포 주소, 2줄 `KEY`와 같은 값, 3줄(선택) 탭 이름에 쓸 PC 이름. 3줄을 비워 두면 Windows의 PC 이름이 내 시트로 전송됩니다.

주소와 열쇠를 아는 사람은 시트에 값을 쓸 수 있으니 `sheet-link.txt`는 공유하지 마세요.

`F8` 카드 점수를 시트로 보내는 것은 내 시트를 연결했을 때만 됩니다. `시트1` 탭 2행에 `캐릭터, 카드, 효과, 구분, 승률변화` 제목을 B열부터 적고, `구분` 탭 1행에 `조건, 구분` 제목을 적습니다.

## AI에게 설치를 맡길 때

AI에게 이 저장소 주소를 주고 "README의 AI 설치 순서대로 설치해줘"라고 하면 됩니다. 아래는 AI가 따라 할 순서입니다.

1. **게임 폴더 찾기**: 사용자가 알려준 위치가 있으면 그곳을 씁니다. 없으면 Steam 설치 폴더의 `steamapps\libraryfolders.vdf`에 적힌 라이브러리마다 `steamapps\common\Slay the Spire 2`가 있는지 확인합니다. 여러 개면 사용자에게 묻습니다.
2. **AIow 찾기**: 구독했는지 사용자에게 묻지 말고, 아래 명령으로 PC에 받아진 파일을 찾습니다. 창작마당 모드는 게임의 `mods` 폴더가 아니라 `steamapps\workshop\content\2868840` 아래에 있으니 `mods`만 보고 없다고 판단하지 않습니다.

   ```powershell
   $game = ''  # 사용자가 알려준 게임 폴더가 있으면 적기
   $steam = 'HKCU:\Software\Valve\Steam', 'HKLM:\SOFTWARE\WOW6432Node\Valve\Steam' | ForEach-Object { $p = Get-ItemProperty $_ -ErrorAction SilentlyContinue; $p.SteamPath; $p.InstallPath } | Where-Object { $_ }
   $libs = @($steam) + @($steam | ForEach-Object { Get-Content "$_\steamapps\libraryfolders.vdf" -Encoding UTF8 -ErrorAction SilentlyContinue } | ForEach-Object { if ($_ -match '"path"\s+"([^"]+)"') { $Matches[1].Replace('\\', '\') } })
   $places = @($libs | ForEach-Object { "$_\steamapps\workshop\content\2868840"; "$_\steamapps\common\Slay the Spire 2\mods" }) + @(if ($game) { "$game\mods" })
   $places | Where-Object { Test-Path -LiteralPath $_ } | ForEach-Object { Get-ChildItem -LiteralPath $_ -Recurse -File -Filter AIow.dll } | ForEach-Object { $_.FullName.ToLower() } | Sort-Object -Unique
   ```

   - 경로가 나오면 AIow가 있는 것입니다. 구독 여부를 묻지 말고 다음으로 넘어갑니다.
   - 아무것도 안 나와도 멈추지 말고 설치를 끝까지 합니다. 끝난 뒤 "AIow 파일을 찾지 못했으니 [AIow 창작마당](https://steamcommunity.com/sharedfiles/filedetails/?id=3856723951)에서 구독하면 작동합니다"라고 한 번만 알립니다.
3. **전송 알리기**: 선택 기록이 기본으로 모드 제작자의 시트에 전송된다는 것을 사용자에게 알리고 괜찮은지 묻습니다. 싫다고 하면 위의 "보내기 싫을 때"대로 게임을 켜기 전에 파일을 만듭니다. 자기 시트를 쓰겠다고 하면 "내 시트에 기록하고 싶을 때"를 따르되, 로그인, 권한 승인, 배포, 열쇠 입력은 사용자에게 맡깁니다.
4. **모드 넣기**: 게임을 끈 상태에서 `<게임 폴더>\mods\CardScorer\`에 `CardScorer.dll`과 `CardScorer.json`을 넣습니다. 두 파일은 [Releases](https://github.com/rang4194/taerang/releases)의 zip에 있고, 없으면 아래 "직접 빌드"로 만듭니다. 게임이 다른 위치에 있으면 `build.ps1`에 `-Game "<게임 폴더>"`를 붙입니다.
5. **확인**: 게임을 켠 뒤 `%APPDATA%\SlayTheSpire2\logs\godot.log`에 `CardScorer: choice log ready`가 있으면 모드가 켜진 것입니다. 문서 폴더는 `[Environment]::GetFolderPath('MyDocuments')`로 찾습니다. 카드 보상을 하나 고르면 그 안의 `CardScorer\선택기록`에 파일이 생깁니다.

지울 때는 `mods\CardScorer` 폴더만 지우면 됩니다.

## 표 모양 바꾸기

`Code.gs` 맨 위의 설정만 고치면 됩니다.

| 설정 | 하는 일 |
|---|---|
| `LOG_TAB_NAME` | 탭 이름 |
| `LOG_RESULT_ONLY` | `true`면 선택 하나당 한 줄로 내 선택과 최선만 비교, `false`면 모든 선택지 표시 |
| `RESULT_COLUMNS` | 한 줄 비교에서 보일 열과 순서 |
| `FOLD_COLUMNS` | 묶어서 접어 둘 열 |
| `LOG_COLUMNS` | 모든 선택지를 볼 때의 열과 순서 |
| `LOG_CHAPTER_SUMMARY` | 오른쪽 챕터별 합계 |

저장하고 시트를 새로고침하면 이미 있는 기록 탭도 새 모양으로 다시 만들어집니다. 이때 기록 탭에 직접 적은 내용은 지워집니다.
앞으로 자동으로 들어올 기록에도 적용하려면 `배포 관리 > 연필 > 새 버전 > 배포`를 누릅니다. 주소는 바뀌지 않습니다.

## 값 읽는 법

- **승률변화** = 고른 뒤 승률 - 현재 승률
- **최선** = 고른 뒤 승률이 가장 높은 선택지
- **최선과 차이** = 내가 고른 것 - 최선
- **AI가 고를 비율** = AI가 그것을 고를 비율. 승률이 아닙니다.
- AIow의 `힌트`와 `승률` 표시는 꺼도 됩니다. 화면에만 안 보이고 기록은 그대로 됩니다.
- 휴식, 유물 상자처럼 AIow가 선택지별 승률을 계산하지 않는 곳은 빈칸입니다.

## 단축키

| 키 | 하는 일 |
|---|---|
| `Ctrl+Alt+F8` | 이 모드 끄기/켜기. 끄면 기록과 전송이 멈춥니다. 게임을 다시 켜면 켜진 상태로 시작합니다. |
| `Shift+Alt+F8` | 지금 판의 선택 기록을 바로 보내기 (평소에는 층이 바뀔 때와 판이 끝날 때 자동) |
| `F8` | 지금 덱에 직업 카드를 하나씩 넣었을 때의 승률 |
| `Shift+F8` | F8 결과 다시 보내기 |
| `Ctrl+F8` | 지난 판의 덱에서 카드를 하나씩 뺐다 넣기 |
| `Ctrl+Shift+F8` | 지난 판의 덱에 직업 카드를 하나씩 추가 |
| `Alt+F8` | 카드, 유물, 체력, 골드, 포션이 승률에 주는 영향 비교 |

`F8` 계열은 혼자 하는 판의 선택 화면에서만 됩니다.

## 알아둘 점

- AIow는 AI 플레이 중에 선택지별 승률을 계산하지 않습니다. 이 모드는 그 계산을 켜고, 끝날 때까지 AI의 클릭을 최대 3초 늦춥니다.
- AIow 내부 구조에 맞춰 만들어서 AIow나 게임이 업데이트되면 작동하지 않을 수 있습니다. (게임 0.115.0, AIow 0.1.0 기준)

## 직접 빌드

.NET SDK가 필요합니다.

```powershell
.\build.ps1 -Dotnet "C:\Program Files\dotnet\dotnet.exe"
```