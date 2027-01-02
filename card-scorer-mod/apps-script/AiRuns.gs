/**
 * AI가 플레이한 선택을 'ai사일런트'처럼 캐릭터마다 탭 하나에 계속 쌓습니다.
 * 직접 누른 기록(판마다 탭 하나)과는 따로이고, 서로 섞이지 않습니다.
 * 모든 선택이 표 하나에 아래로 쌓이고, 제목 줄의 필터로 종류를 골라 봅니다. 위쪽은 종류별 요약입니다. 같은 판이 다시 오면 그 판의 줄만 바꾸고, 새 줄은 맨 아래에 덧붙입니다.
 * 탭에는 최근 판만 보여주고, 모든 판은 캐릭터마다 하나씩 있는 숨긴 백업 탭에 압축해 둡니다. 통계는 백업의 모든 판으로 냅니다.
 */
const AI_TAB = 'ai{캐릭터}';
// 탭 이름에 쓸 짧은 이름
const AI_NAMES = { '네크로바인더': '네크', '아이언클래드': '아이언' };
// 위쪽 요약에서 선택을 묶는 다섯 가지
const AI_BLOCKS = ['지도 선택', '미지 선택', '카드 선택', '상인 선택', '그 외 (휴식·보물·보상)'];
const AI_COLUMNS = ['판', '결과', '위치', '종류', '고른 것', '최선', '최선과 차이', '승률변화', '현재 승률', 'AI가 고를 비율', '선택지', '가진 카드', '유물', '포션', 'PC', '판 번호'];
// 가진 카드, 유물, 포션은 길어서 카드 선택과 상인 선택에만 적습니다. (AI_BLOCKS의 순서)
const AI_HELD_BLOCKS = [2, 3];
// 열 구성을 바꾸면 이 값도 바꿉니다. 예전 구성으로 만든 탭은 다음 기록이 올 때 백업으로 새로 그립니다.
const AI_LAYOUT = 'AI 구성 3';
const AI_WIDTHS = { '판': 120, '결과': 75, '위치': 110, '종류': 80, '고른 것': 150, '최선': 150, '최선과 차이': 95, '승률변화': 95, '현재 승률': 95, 'AI가 고를 비율': 95, '선택지': 260, '가진 카드': 360, '유물': 200, '포션': 150, 'PC': 100, '판 번호': 60 };
const AI_NUMBERS = ['최선과 차이', '승률변화', '현재 승률', 'AI가 고를 비율'];
const AI_SUMMARY = ['선택 횟수', '최선 비율', '최선과 차이 평균', '승률변화 평균'];
const AI_FIRST_ROW = 8;
// 캐릭터 탭에 보여줄 최근 판의 개수. 구글 시트는 파일 하나에 1,000만 칸까지라, 전부 보여주면 넘칠 수 있습니다.
const AI_SHOWN = 300;
// 이만큼 넘치면 오래된 판의 줄을 탭에서 뺍니다. (백업에는 남습니다)
const AI_SPARE = 30;
// 모드가 여러 판을 한 번에 보낼 때 판 사이에 넣는 줄
const RUN_BREAK = '-----';

/** 모드가 보낸 판들을 나눠서 AI 기록은 AI 탭에, 나머지는 원래 자리에 저장합니다. */
function saveRuns(lines, shared) {
  const runs = [[]];
  for (const line of lines) {
    if (line === RUN_BREAK) runs.push([]);
    else runs[runs.length - 1].push(line);
  }
  const ai = [];
  let count = 0;
  let problem = null;
  for (const run of runs) {
    try {
      const ready = shared ? checkShared(run) : run;
      if (ready.length < 3) throw new Error('받은 선택 기록이 없습니다.');
      if (JSON.parse(ready[0]).ai === true) ai.push(ready);
      else count += saveLog(ready);
    } catch (error) {
      // 한 판이 잘못돼도 같이 온 다른 판은 저장합니다.
      problem = error;
      console.warn('저장하지 못한 판: ' + error);
    }
  }
  if (ai.length) count += saveAiRuns(ai);
  if (problem && !count) throw problem;
  return count;
}

function saveAiRuns(runs) {
  splitOldBackup();
  let count = 0;
  let full = '';
  for (const [name, group] of groupAiRuns(runs)) {
    const saved = backupAiRuns(name, group);
    if (saved.length < group.length) full = `${name} 기록이 가득 찼습니다. (${AI_LIMIT}판)`;
    if (!saved.length) continue;
    writeAiTabs(name, saved);
    count += saved.reduce((sum, lines) => sum + lines.length - 2, 0);
  }
  if (full) console.warn(full);
  // 다른 캐릭터의 판은 저장됐으므로, 저장한 것이 하나도 없을 때만 오류로 답합니다.
  if (full && !count) throw new Error(full);
  return count;
}

/** 저장한 판들을 AI 탭, 전투 탭, 통계에 적습니다. */
function writeAiTabs(name, runs) {
  if (isAiTabReady(name)) writeAiTab(name, runs);
  else rebuildAiTab(name);
  try {
    saveAiFights(name, runs);
  } catch (error) {
    console.warn('전투 탭을 적지 못했습니다: ' + error); // 백업에는 이미 저장됐습니다.
  }
  try {
    // 모든 판을 다시 세는 일이라 느립니다. 끝난 판이 왔거나 마지막으로 센 지 오래됐을 때만 합니다.
    if (runs.some(lines => JSON.parse(lines[0]).result) || areAiStatsOld(name)) refreshAiStats(name);
  } catch (error) {
    console.warn('통계를 만들지 못했습니다: ' + error);
  }
  try {
    orderAiTabs();
  } catch (error) {
    console.warn('AI 탭을 정렬하지 못했습니다: ' + error); // 순서만의 문제라 기록은 그대로 둡니다.
  }
}

function groupAiRuns(runs) {
  const tabs = new Map();
  for (const lines of runs) {
    const character = JSON.parse(lines[0]).character;
    const name = AI_TAB.replace('{캐릭터}', AI_NAMES[character] || character).replace(/[\[\]*?:\/\\]/g, ' ');
    if (!tabs.has(name)) tabs.set(name, []);
    tabs.get(name).push(lines);
  }
  return tabs;
}

/** 시트를 열 때 지워진 AI 탭을 백업에서 되살립니다. */
function restoreAiTabs() {
  for (const name of aiNames()) {
    if (!findAiTab(name)) rebuildAiTab(name);
    if (!findFightTab(name)) rebuildAiFights(name);
  }
}

function findAiTab(name) {
  return findNoted(name, 'AI 기록 ' + name);
}

function isAiTabReady(name) {
  const sheet = findAiTab(name);
  return sheet !== null && sheet.getRange(2, 1).getNote() === AI_LAYOUT;
}

/** 열 구성이 예전 것인 AI 탭을 백업으로 새로 그리고, 통계를 다시 셉니다. */
function updateAiTabs() {
  const lock = LockService.getScriptLock();
  lock.waitLock(20000);
  try {
    splitOldBackup();
    for (const name of aiNames()) {
      if (!isAiTabReady(name)) rebuildAiTab(name);
      if (!findFightTab(name)) rebuildAiFights(name);
      refreshAiStats(name);
    }
  } finally {
    lock.releaseLock();
  }
}

function aiTab(name) {
  const found = findAiTab(name);
  if (found && isAiTabReady(name)) return found;
  if (found) {
    found.clear();
    found.getRange(1, 1).setNote('AI 기록 ' + name); // 도중에 멈춰도 다음에 이 탭을 다시 찾습니다.
  }
  const sheet = found || emptyTab(name, 0);
  if (sheet.getFilter()) sheet.getFilter().remove();
  if (sheet.getMaxRows() > 1000) sheet.deleteRows(1001, sheet.getMaxRows() - 1000);
  drawTable(sheet, AI_FIRST_ROW, AI_COLUMNS, column => AI_NUMBERS.includes(column) ? '0.00%' : '@', AI_COLUMNS.map(column => AI_WIDTHS[column]));
  sheet.getRange(2, 1, 1, AI_BLOCKS.length + 1).setValues([['종류별 요약', ...AI_BLOCKS]]).setBackground('#d9ead3').setWrapStrategy(SpreadsheetApp.WrapStrategy.WRAP);
  sheet.getRange(3, 1, AI_SUMMARY.length, 1).setValues(AI_SUMMARY.map(label => [label]));
  sheet.getRange(3, 2, AI_SUMMARY.length, AI_BLOCKS.length).setNumberFormats(['0', '0.0%', '0.00%', '0.00%'].map(format => AI_BLOCKS.map(() => format)));
  sheet.getRange(1, 1).setNote('AI 기록 ' + name);
  return sheet;
}

/** 제목 줄의 필터가 모든 줄에 걸리게 합니다. 골라 둔 조건은 그대로 둡니다. */
function fitAiFilter(sheet) {
  const old = sheet.getFilter();
  const width = AI_COLUMNS.length;
  if (old && old.getRange().getLastRow() >= sheet.getLastRow()) return;
  const chosen = old ? AI_COLUMNS.map((_, i) => old.getColumnFilterCriteria(i + 1)) : [];
  if (old) old.remove();
  const filter = sheet.getRange(AI_FIRST_ROW - 1, 1, sheet.getMaxRows() - AI_FIRST_ROW + 2, width).createFilter();
  chosen.forEach((criteria, i) => { if (criteria) filter.setColumnFilterCriteria(i + 1, criteria); });
}

/** 백업에 있는 최근 판들로 AI 탭을 새로 만듭니다. */
function rebuildAiTab(name) {
  const runs = [];
  eachAiRun(name, AI_SHOWN, lines => runs.push(lines));
  if (runs.length) writeAiTab(name, runs);
}

function writeAiTab(name, runs) {
  const sheet = aiTab(name);
  const rows = new Map(runs.map(lines => [JSON.parse(lines[0]).id, aiChoices(lines).map(({ cells }) => AI_COLUMNS.map(title => cells[title]))]));
  const shown = updateRuns(sheet, AI_FIRST_ROW, 1, AI_COLUMNS.length, rows);
  if (shown.size > AI_SHOWN + AI_SPARE) trimAiTab(name, sheet);
  try {
    fitAiFilter(sheet);
  } catch (error) {
    console.warn('필터를 걸지 못했습니다: ' + error); // 보기만의 문제라 기록은 그대로 둡니다.
  }
  sheet.getRange(2, 1).setNote(AI_LAYOUT); // 다 적은 다음에 표시해야, 도중에 멈춘 탭을 다시 그립니다.
}

/** 최근 판만 남기고 오래된 판의 줄을 탭에서 뺍니다. 백업은 그대로입니다. */
function trimAiTab(name, sheet) {
  const backup = aiBackupTab(name);
  const last = backup.getLastRow();
  const from = Math.max(1, last - AI_SHOWN + 1);
  const keep = new Set(backup.getRange(from, 1, last - from + 1, 1).getValues().map(row => row[0]));
  const width = AI_COLUMNS.length;
  const count = sheet.getLastRow() - AI_FIRST_ROW + 1;
  const rows = sheet.getRange(AI_FIRST_ROW, 1, count, width).getValues().filter(row => keep.has(row[width - 1]));
  putRows(sheet, AI_FIRST_ROW, 1, Array.from({ length: count }, (_, i) => [i, rows[i] || Array(width).fill('')]));
  const spare = sheet.getMaxRows() - (AI_FIRST_ROW - 1 + rows.length) - 500;
  if (spare > 0) sheet.deleteRows(sheet.getMaxRows() - spare + 1, spare);
}

/** 한 판의 기록을 선택 하나당 한 줄로 줄입니다. */
function aiChoices(lines) {
  const { run, items } = readAiRun(lines);
  fillHeld(items);
  const choices = new Map();
  for (const item of items) {
    if (item.kind === FIGHT_KIND) continue; // 전투는 전투 탭에 따로 적습니다. (AiFights)
    if (!choices.has(item.no)) choices.set(item.no, []);
    choices.get(item.no).push(item);
  }
  const usual = { '지도': 0, '이벤트': 1, '상점': 3, '휴식': 4, '유물 상자': 4, '보상': 4, '수정구': 4, '기타': 4 };
  const percent = value => (value * 100).toFixed(1) + '%';
  return [...choices.values()].map(options => {
    const first = options[0];
    const mine = options.filter(item => item.picked === '1');
    const scored = options.filter(item => item.win !== '');
    const best = scored.length ? scored.reduce((a, b) => Number(b.win) > Number(a.win) ? b : a) : null;
    const block = first.kind in usual ? usual[first.kind] : 2;
    const held = AI_HELD_BLOCKS.includes(block);
    const win = mine.length === 1 && mine[0].win !== '' ? Number(mine[0].win) : '';
    return {
      block,
      cells: {
        '판': run.time,
        '결과': run.result || '진행 중',
        '위치': `${first.chapter}-${first.room} ${first.place}`.trim(),
        '종류': first.kind,
        '고른 것': mine.map(item => item.option).join(', '),
        '최선': !best ? '' : win === Number(best.win) ? mine[0].option : best.option,
        '최선과 차이': win === '' ? '' : win - best.win,
        '승률변화': win === '' ? '' : win - first.base,
        '현재 승률': first.base === '' ? '' : Number(first.base),
        'AI가 고를 비율': mine.length === 1 && mine[0].share !== '' ? Number(mine[0].share) : '',
        '가진 카드': held ? first.deckCards : '',
        '유물': held ? first.relicNames : '',
        '포션': held ? first.potionNames : '',
        '선택지': options.map(item => item.win === '' ? item.option : `${item.option} ${percent(item.win)}`).join(' / '),
        'PC': aiSender(run.pc),
        '판 번호': run.id,
      },
    };
  });
}
