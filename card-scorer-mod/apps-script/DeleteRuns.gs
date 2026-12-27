/**
 * 선택 기록을 모두 지웁니다. 숨긴 원본을 비우고 판별 기록 탭을 전부 삭제합니다.
 * 기록 탭은 1행 메모로 알아보므로 시트1, 구분처럼 직접 만든 탭은 그대로 남습니다.
 * 잘못 지웠으면 구글 시트의 파일 > 버전 기록에서 되돌릴 수 있습니다.
 */
function resetRuns() {
  const ui = SpreadsheetApp.getUi();
  const answer = ui.alert('기록 전체 초기화', '모든 판의 기록과 기록 탭을 지웁니다. 계속할까요?', ui.ButtonSet.YES_NO);
  if (answer !== ui.Button.YES) return;

  // 모드가 기록을 보내는 중이면 끝날 때까지 기다립니다.
  const lock = LockService.getScriptLock();
  lock.waitLock(20000);
  let count;
  try {
    const book = SpreadsheetApp.getActive();
    const raw = book.getSheetByName('_선택기록 원본');
    const isRun = sheet => sheet.getRange(1, 1, 1, Math.min(2, sheet.getMaxColumns())).getNotes()[0].some(note => note.startsWith('선택기록\n'));
    const sheets = book.getSheets();
    const runs = sheets.filter(sheet => sheet.getName() !== '_선택기록 원본' && isRun(sheet));
    const gone = new Set(runs.map(sheet => sheet.getSheetId()));

    if (raw) raw.clearContents();
    // 보이는 탭이 하나는 있어야 합니다.
    if (!sheets.some(sheet => !sheet.isSheetHidden() && !gone.has(sheet.getSheetId()))) book.insertSheet(0);
    runs.forEach(sheet => book.deleteSheet(sheet));
    SpreadsheetApp.flush();
    count = runs.length;
  } finally {
    lock.releaseLock();
  }
  ui.alert('초기화했습니다. 기록 탭 ' + count + '개를 지웠습니다.');
}

/** 탭 이름에 쓸 이름. '기록 이름 바꾸기'로 정한 것이 없으면 모드가 보낸 이름 그대로입니다. */
function shownName(pc) {
  const saved = SpreadsheetApp.getActive().getDeveloperMetadata().find(item => item.getKey() === 'name:' + pc);
  return saved ? saved.getValue() : pc;
}

/** 지금 연 기록 탭을 보낸 사람의 이름을 바꿉니다. 그 사람의 다른 탭과 앞으로 올 기록에도 적용됩니다. */
function renameSender() {
  const ui = SpreadsheetApp.getUi();
  const book = SpreadsheetApp.getActive();
  const raw = book.getSheetByName(RAW_SHEET);
  const runs = new Map();
  for (const [id, line] of raw ? raw.getDataRange().getValues() : []) {
    if (id !== '' && !runs.has(id)) runs.set(id, JSON.parse(line));
  }
  const open = runs.get((logNote(book.getActiveSheet()) || {}).id);
  const senders = [...new Set([...runs.values()].map(run => run.pc))];
  const pc = open ? open.pc : senders.length === 1 ? senders[0] : null;
  if (!pc) return ui.alert('이름을 바꿀 사람의 기록 탭을 연 다음 다시 눌러 주세요.');

  const answer = ui.prompt('기록 이름 바꾸기', `지금 이름: ${shownName(pc)}\n새 이름을 적어 주세요.`, ui.ButtonSet.OK_CANCEL);
  const name = answer.getResponseText().replace(/[\[\]*?:\/\\${}]/g, ' ').trim().slice(0, 30);
  if (answer.getSelectedButton() !== ui.Button.OK || !name) return;

  const lock = LockService.getScriptLock();
  lock.waitLock(20000);
  let count = 0;
  try {
    const saved = book.getDeveloperMetadata().find(item => item.getKey() === 'name:' + pc);
    if (saved) saved.setValue(name);
    else book.addDeveloperMetadata('name:' + pc, name);
    for (const sheet of book.getSheets()) {
      const run = runs.get((logNote(sheet) || {}).id);
      if (!run || run.pc !== pc) continue;
      const wanted = LOG_TAB_NAME.replace('{PC}', name).replace('{캐릭터}', run.character).replace('{시간}', run.time).replace('{승천}', run.ascension)
        .replace(/[\[\]*?:\/\\]/g, ' ').slice(0, 90);
      if (sheet.getName() === wanted || book.getSheetByName(wanted)) continue;
      sheet.setName(wanted);
      count++;
    }
  } finally {
    lock.releaseLock();
  }
  ui.alert(`'${name}'(으)로 바꿨습니다. 탭 ${count}개의 이름을 고쳤고, 앞으로 올 기록에도 적용됩니다.`);
}
