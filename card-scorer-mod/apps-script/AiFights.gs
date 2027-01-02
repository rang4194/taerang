/**
 * 'ai사일런트전투' 탭: AI가 끝낸 전투를 한 줄씩 쌓습니다. (모드 0.5.0부터)
 * 값은 AI 기록과 같이 오고 같은 백업에 들어가므로, 탭을 지워도 되살아납니다. 같은 판이 다시 오면 그 판의 줄만 바꿉니다. 최근 판만이 아니라 백업의 모든 판이 있습니다.
 */
const FIGHT_KIND = '전투';
const FIGHT_COLUMNS = ['판', '결과', '위치', '적', '턴', '잃은 체력', '남은 체력', '최대 체력', '쓴 포션', '쓴 카드', 'PC', '판 번호'];
const FIGHT_WIDTHS = [120, 60, 110, 170, 50, 75, 75, 75, 180, 520, 100, 60];
const FIGHT_NUMBERS = ['턴', '잃은 체력', '남은 체력', '최대 체력'];
const FIGHT_FIRST_ROW = 3;

/** 새로 온 판들의 전투를 적습니다. 탭이 없으면 백업에 있는 판까지 모두 적습니다. */
function saveAiFights(name, runs) {
  if (findFightTab(name)) writeAiFights(name, runs.map(lines => [JSON.parse(lines[0]).id, aiFights(lines)]));
  else if (runs.some(lines => aiFights(lines).length)) rebuildAiFights(name);
}

function rebuildAiFights(name) {
  const fights = [];
  eachAiRun(name, 0, lines => fights.push([JSON.parse(lines[0]).id, aiFights(lines)]));
  if (fights.some(([, rows]) => rows.length)) writeAiFights(name, fights);
}

function findFightTab(name) {
  return findNoted(name + '전투', 'AI 전투 ' + name);
}

/** 한 판의 전투를 FIGHT_COLUMNS 순서의 줄로 만듭니다. */
function aiFights(lines) {
  const { run, items } = readAiRun(lines);
  const number = value => value === undefined || value === '' ? '' : Number(value);
  return items.filter(item => item.kind === FIGHT_KIND).map(item => [
    run.time, run.result || '진행 중', `${item.chapter}-${item.room} ${item.place}`.trim(), item.option,
    number(item.turns), number(item.hpLost), number(item.hp), number(item.maxHp), item.potions || '', item.cards || '', aiSender(run.pc), run.id,
  ]);
}

function writeAiFights(name, fights) {
  updateRuns(findFightTab(name) || fightTab(name), FIGHT_FIRST_ROW, 1, FIGHT_COLUMNS.length, new Map(fights));
}

function fightTab(name) {
  const sheet = emptyTab(name + '전투', newRunPlace(SpreadsheetApp.getActive()));
  drawTable(sheet, FIGHT_FIRST_ROW, FIGHT_COLUMNS, column => FIGHT_NUMBERS.includes(column) ? '0' : '@', FIGHT_WIDTHS);
  const all = title => {
    const letter = String.fromCharCode(65 + FIGHT_COLUMNS.indexOf(title));
    return `${letter}${FIGHT_FIRST_ROW}:${letter}`;
  };
  sheet.getRange(1, 1).setFormula(`="전투 "&COUNT(${all('턴')})&"번 · 평균 "&IFERROR(TEXT(AVERAGE(${all('턴')}),"0.0"),"-")&"턴 · 평균 잃은 체력 "&IFERROR(TEXT(AVERAGE(${all('잃은 체력')}),"0.0"),"-")`);
  sheet.getRange(1, 1).setNote('AI 전투 ' + name);
  return sheet;
}
