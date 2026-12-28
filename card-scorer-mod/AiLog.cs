using System;
using System.Collections.Generic;
using System.IO;
using System.Linq;
using System.Text;
using Godot;

namespace CardScorer;

// AI log: what AIow's AI play chooses outside combat goes to a log of its own, apart from the user's choices.
// It is not sent floor by floor but collected and sent together every three minutes, into one sheet tab per character.
// The list of runs still to be sent is kept in a file, so closing the game in between loses nothing.
public static partial class Entry
{
	private const ulong BatchMs = 180_000;
	private const int BatchRuns = 10;
	// Stands between two runs in one message. The sheet script splits on it.
	private const string RunBreak = "-----";

	private static HashSet<string>? batch;
	private static ulong nextBatch;
	private static string[] inFlight = Array.Empty<string>();

	private static string AiPath(string seed) => Path.Combine(OutDir, "선택기록", $"ai-{seed}.tsv");

	private static string BatchFile => Path.Combine(OutDir, "AI 보낼 목록.txt");

	private static HashSet<string> Batch => batch ??= File.Exists(BatchFile) ? File.ReadAllLines(BatchFile).Select(l => l.Trim()).Where(l => l.Length > 0).ToHashSet() : new HashSet<string>();

	// Runs being sent right now stay in the file until the sheet has answered.
	private static void SaveBatch() => File.WriteAllLines(BatchFile, Batch.Union(inFlight), new UTF8Encoding(false));

	private static void AddToBatch(string seed)
	{
		if (Batch.Add(seed)) SaveBatch();
	}

	private static bool BatchDue(ulong time)
	{
		if (nextBatch == 0) nextBatch = time + BatchMs;
		if (time < nextBatch) return false;
		nextBatch = time + BatchMs;
		string[] seeds = Batch.Where(s => File.Exists(AiPath(s))).Take(BatchRuns).ToArray();
		if (seeds.Length == 0) return false;
		(string Url, string Key)? own = Link();
		// Sending is switched off or the link file is broken: the logs stay on this PC.
		if (own == null && !Shared) return false;
		string log = string.Join($"\n{RunBreak}\n", seeds.Select(s => File.ReadAllText(AiPath(s)).Trim().TrimStart('\uFEFF')));
		Batch.ExceptWith(seeds);
		inFlight = seeds;
		Send(own, log, silent: true);
		return true;
	}

	// A failed batch goes out again with the next one.
	private static void BatchAnswered(bool ok)
	{
		if (inFlight.Length == 0) return;
		if (!ok) Batch.UnionWith(inFlight);
		inFlight = Array.Empty<string>();
		SaveBatch();
	}

	private static void SendNow()
	{
		if (Batch.Count == 0) { SendLog(); return; }
		nextBatch = 1;
		Say("AI 선택 기록을 시트로 보내요.", 6);
	}

	private static void ToggleAiLog()
	{
		aiLog = !aiLog;
		Say(aiLog ? "AI 선택 기록 켜짐 (3분마다 시트로 전송)" : "AI 선택 기록 꺼짐 (Ctrl+Shift+F8: 켜기)", 5);
	}
}
