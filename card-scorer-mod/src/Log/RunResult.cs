using System;
using System.Collections.Generic;
using System.Globalization;
using System.IO;
using System.Linq;
using System.Text;
using System.Text.Json;
using MegaCrit.Sts2.Core.Runs;
using MegaCrit.Sts2.Core.Saves;

namespace CardScorer;

// Run result: the game saves a history file when a run is won, lost or abandoned. The result is copied from there into
// the first line of that run's choice log, and the log is sent once more. The sheet script then closes the run's tab with it.
public static partial class Entry
{
	private const ulong ResultCheckMs = 2000;
	// On the first check, runs that ended before this version was installed (or while the game was closing) are picked up too.
	private const int CatchUp = 3;

	private static HashSet<string>? seenHistory;
	private static ulong nextResultCheck;
	private static readonly Queue<string> ended = new();

	private static void CheckResults(ulong time)
	{
		if (time < nextResultCheck) return;
		nextResultCheck = time + ResultCheckMs;
		bool first = seenHistory == null;
		// The profile is certainly loaded once a run is open.
		if (first && RunManager.Instance is not { IsInProgress: true }) return;

		List<string> names = SaveManager.Instance.GetAllRunHistoryNames().ToList();
		IEnumerable<string> fresh = first
			? Unfinished(names.OrderByDescending(StartOf).ToList())
			: names.Where(n => !seenHistory!.Contains(n)).ToList();
		seenHistory ??= new HashSet<string>(names.Except(fresh));
		foreach (string name in fresh)
		{
			RunHistory? run = SaveManager.Instance.LoadRunHistory(name).SaveData;
			// Not readable yet: tried again on the next check, except for old files.
			if (run == null && !first) continue;
			seenHistory.Add(name);
			if (run == null) continue;
			Safely(() => { if (AddResult(LogPath(run.Seed), run, late: first)) ended.Enqueue(run.Seed); });
			Safely(() => { if (AddResult(AiPath(run.Seed), run, late: first)) AddToBatch(run.Seed); });
		}
	}

	// History files are named after the start time of the run.
	private static long StartOf(string name) => long.TryParse(Path.GetFileNameWithoutExtension(name), out long at) ? at : 0;

	// The latest runs, and older ones that started shortly before a log that has no result yet.
	private static List<string> Unfinished(List<string> names)
	{
		var open = new List<long>();
		string folder = Path.GetDirectoryName(LogPath(""))!;
		if (Directory.Exists(folder)) foreach (string file in Directory.GetFiles(folder, "*.tsv")) Safely(() =>
		{
			var info = JsonSerializer.Deserialize<Dictionary<string, object>>(File.ReadLines(file).First())!;
			if (info.ContainsKey("result") || !info.TryGetValue("time", out object? time)) return;
			if (DateTime.TryParseExact(time.ToString(), "yy-MM-dd HH.mm", CultureInfo.InvariantCulture, DateTimeStyles.AssumeLocal, out DateTime at)) open.Add(new DateTimeOffset(at).ToUnixTimeSeconds());
		});
		return names.Where((name, i) => i < CatchUp || open.Any(at => StartOf(name) < at + 60 && StartOf(name) > at - 86400)).Take(100).ToList();
	}

	private static bool AddResult(string path, RunHistory run, bool late)
	{
		if (!File.Exists(path)) return false;
		string[] lines = File.ReadAllLines(path);
		var info = JsonSerializer.Deserialize<Dictionary<string, object>>(lines[0])!;
		if (lines.Length < 3 || info.ContainsKey("result")) return false;

		DateTime end = DateTime.Now;
		if (late)
		{
			// The history has no end time, so the later of start + play time and the last logged choice is used.
			end = DateTimeOffset.FromUnixTimeSeconds(run.StartTime).LocalDateTime.AddSeconds(run.RunTime);
			DateTime last = File.GetLastWriteTime(path);
			if (last > end) end = last;
		}
		info["result"] = run.Win ? "승리" : run.WasAbandoned ? "중단" : "패배";
		if (run.Acts.Count > 0) info["act1"] = run.Acts[0].Entry;
		info["endFloor"] = run.MapPointHistory.Sum(act => act.Count);
		info["endTime"] = end.ToString("yy-MM-dd HH.mm", CultureInfo.InvariantCulture);
		lines[0] = JsonSerializer.Serialize(info);
		File.WriteAllText(path, string.Join("\n", lines) + "\n", new UTF8Encoding(true));
		return true;
	}
}
