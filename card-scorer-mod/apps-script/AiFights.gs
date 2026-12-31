/**
 * 'ai사일런트전투' 탭: AI가 끝낸 전투를 한 줄씩 쌓습니다. (모드 0.5.0부터)
 * 값은 AI 기록과 같이 오고 같은 백업에 들어가므로, 탭을 지워도 되살아납니다. 같은 판이 다시 오면 그 판의 줄만 바꿉니다.
 */
const FIGHT_KIND = '전투';
const FIGHT_COLUMNS = ['판', '결과', '위치', '적', '턴', '잃은 체력', '남은 체력', '최대 체력', '쓴 포션', '쓴 카드', 'PC', '판 번호'];
const FIGHT_WIDTHS = [120, 60, 110, 170, 50, 75, 75, 75, 180, 520, 100, 60];
const FIGHT_NUMBERS = ['턴', '잃은 체력', '남은 체력', '최대 체력'];
const FIGHT_FIRST_ROW = 3;

/** 새로 온 판들의 전투를 적습니다. 탭이 없으면 백업에 있는 판까지 모두 적습니다. */
function saveAiFights(name, runs) {
  if (findFightTab(name)) return writeAiFights(name, runs);
  if (runs.some(lines => aiFights(lines).length)) writeAiFights(name, groupAiRuns(readAiBackup()).get(name));
}

/** 전투 탭도 A1 메모로 알아봅니다. */
function findFightTab(name) {
  const book = SpreadsheetApp.getActive();
  const isMine = sheet => sheet && sheet.getRange(1, 1).getNote() === 'AI 전투 ' + name;
  const sheet = book.getSheetByName(name + '전투');
  return isMine(sheet) ? sheet : book.getSheets().find(isMine) || null;
}

/** 한 판의 전투를 FIGHT_COLUMNS 순서의 줄로 만듭니다. */
function aiFights(lines) {
  const run = JSON.parse(lines[0]);
  const names = lines[1].split('\t');
  const items = lines.slice(2).map(line => Object.fromEntries(line.split('\t').map((value, i) => [names[i], value])));
  if (!items.some(item => item.kind === FIGHT_KIND)) return [];
  markChapters(items);
  const number = value => value === undefined || value === '' ? '' : Number(value);
  return items.filter(item => item.kind === FIGHT_KIND).map(item => [
    run.time, run.result || '진행 중', `${item.chapter}-${item.room} ${item.place}`.trim(), item.option,
    number(item.turns), number(item.hpLost), number(item.hp), number(item.maxHp), item.potions || '', item.cards || '', aiSender(run.pc), run.id,
  ]);
}

function writeAiFights(name, runs) {
  const added = runs.flatMap(aiFights);
  let sheet = findFightTab(name);
  if (!sheet && !added.length) return;
  sheet = sheet || fightTab(name);
  const width = FIGHT_COLUMNS.length;
  const old = Math.max(sheet.getLastRow() - FIGHT_FIRST_ROW + 1, 0);
  const incoming = new Set(runs.map(lines => JSON.parse(lines[0]).id));
  const kept = (old ? sheet.getRange(FIGHT_FIRST_ROW, 1, old, width).getValues() : []).filter(row => row[width - 1] !== '' && !incoming.has(row[width - 1]));
  const rows = [...kept, ...added];
  const mean = title => {
    const values = rows.map(row => row[FIGHT_COLUMNS.indexOf(title)]).filter(value => value !== '');
    return values.length ? (values.reduce((a, b) => a + b, 0) / values.length).toFixed(1) : '-';
  };
  sheet.getRange(1, 1).setValue(`전투 ${rows.length}번 · 평균 ${mean('턴')}턴 · 평균 잃은 체력 ${mean('잃은 체력')}`);
  // 줄이 줄었을 때 예전 값이 남지 않도록 있던 줄까지 덮어씁니다.
  const grid = [...rows, ...Array.from({ length: Math.max(old - rows.length, 0) }, () => Array(width).fill(''))];
  if (!grid.length) return;
  const missing = FIGHT_FIRST_ROW + grid.length - 1 - sheet.getMaxRows();
  if (missing > 0) sheet.insertRowsAfter(sheet.getMaxRows(), missing + 500);
  sheet.getRange(FIGHT_FIRST_ROW, 1, grid.length, width).setValues(grid);
}

function fightTab(name) {
  const book = SpreadsheetApp.getActive();
  const base = name + '전투';
  let title = base;
  let sheet = book.getSheetByName(title);
  // 같은 이름으로 직접 만든 탭에 내용이 있으면 건드리지 않습니다.
  for (let n = 2; sheet && sheet.getLastRow() > 0; n++) {
    title = `${base} (${n})`;
    sheet = book.getSheetByName(title);
  }
  if (!sheet) sheet = book.insertSheet(title, newRunPlace(book));
  const width = FIGHT_COLUMNS.length;
  sheet.getRange(1, 1, sheet.getMaxRows(), width).setHorizontalAlignment('center').setVerticalAlignment('middle').setWrapStrategy(SpreadsheetApp.WrapStrategy.CLIP);
  sheet.getRange(1, 1, 2, width).setFontWeight('bold');
  sheet.getRange(1, 1).setHorizontalAlignment('left').setWrapStrategy(SpreadsheetApp.WrapStrategy.OVERFLOW);
  sheet.getRange(2, 1, 1, width).setValues([FIGHT_COLUMNS]).setBackground('#eeeeee');
  FIGHT_COLUMNS.forEach((column, i) => {
    sheet.getRange(FIGHT_FIRST_ROW, i + 1, sheet.getMaxRows() - FIGHT_FIRST_ROW + 1, 1).setNumberFormat(FIGHT_NUMBERS.includes(column) ? '0' : '@');
    sheet.setColumnWidth(i + 1, FIGHT_WIDTHS[i]);
  });
  sheet.setFrozenRows(2);
  sheet.getRange(1, 1).setNote('AI 전투 ' + name);
  return sheet;
}
