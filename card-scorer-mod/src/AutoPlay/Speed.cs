using System;
using System.Globalization;
using System.IO;
using System.Linq;
using System.Threading;
using Godot;
using HarmonyLib;
using MegaCrit.Sts2.Core.Combat;
using MegaCrit.Sts2.Core.Commands;
using MegaCrit.Sts2.Core.Saves;
using MegaCrit.Sts2.Core.Saves.Managers;
using MegaCrit.Sts2.Core.Settings;

namespace CardScorer;

// Own speeds: while their switch in the F8 panel is on, the speeds set there are used, with or without the auto next
// run. They only take the place of the settings of AIow and SpeedX as those are read. Nothing is written there, so
// switching them off brings their settings back. Like the other switches, off when the game starts.
public static partial class Entry
{
	private static readonly float[] GameSpeeds = { 1f, 1.5f, 2f, 2.5f, 3f, 4f, 5f, 6f, 7f, 8f };
	private static readonly float[] WaitSpeeds = { 1f, 2f, 5f, 10f, 20f, 50f, 100f };
	private static readonly float[] Delays = { 0f, 10f, 20f, 30f, 50f, 100f, 200f, 300f, 500f, 1000f };
	private static readonly float[] OffOn = { 0f, 1f };

	// AIow never goes below this by itself, and looks at the game only this often.
	private const int AiowMinMs = 50;
	// An odd number, so the mod recognises its own value when the game hands it back later.
	private const int FastFps = 121;
	private const int Skip = 5;

	// Game speed, wait speed in and out of combat, delay in and out of combat, skip the game's own waits (1 or 0).
	private static readonly float[] speeds = { 8f, 100f, 20f, 0f, 0f, 1f };

	private static bool speedOn;
	private static bool fastFrames;
	private static FastModeType? fastModeBefore;
	private static DisplayServer.VSyncMode vsyncBefore;
	private static object? dwellOn;
	private static long dwellSince;
	[ThreadStatic] private static float askedWait;

	private static bool OwnSpeed => speedOn && !off;

	private static bool InFight => CombatManager.Instance is { IsInProgress: true };

	private static string SpeedPath => Path.Combine(OutDir, "속도.txt");

	private static void SetSpeeds(Harmony harmony, Func<string, HarmonyMethod> mine)
	{
		Safely(LoadSpeeds);
		Type controller = AiowType("Sts2AiMod.AiPlayController");
		harmony.Patch(controller.GetMethod("Update", Any)!, prefix: mine(nameof(UseSpeed)));
		harmony.Patch(controller.GetMethod("Spacing", Any)!, postfix: mine(nameof(UseSpacing)));
		harmony.Patch(AiowType("Sts2AiMod.AiPacing").GetMethod("Delay", Any)!, postfix: mine(nameof(UseDelay)));
		harmony.Patch(AiowType("Sts2AiMod.ModEntry+Session").GetMethod("MayAct", Any)!, prefix: mine(nameof(MayActSooner)));
		// SpeedX shortens the same waits. The first of these sees the time the game asked for, the second has the last word.
		var wait = typeof(Cmd).GetMethod("Wait", new[] { typeof(float), typeof(CancellationToken), typeof(bool) })!;
		HarmonyMethod first = mine(nameof(SeeWait)), last = mine(nameof(UseWait));
		first.priority = Priority.First;
		last.priority = Priority.Last;
		harmony.Patch(wait, prefix: first);
		harmony.Patch(wait, prefix: last);
		harmony.Patch(typeof(PrefsSaveManager).GetMethod("SavePrefs")!, prefix: mine(nameof(SaveOwnMode)), finalizer: mine(nameof(SavedOwnMode)));
	}

	private static void UseSpeed(ref float speed)
	{
		if (OwnSpeed) speed = speeds[0];
	}

	private static void SeeWait(float seconds) => askedWait = seconds;

	private static void UseWait(ref float seconds)
	{
		if (OwnSpeed && askedWait > 0f) seconds = askedWait / speeds[InFight ? 1 : 2];
	}

	private static void UseDelay(bool combat, ref int __result)
	{
		if (OwnSpeed) __result = (int)speeds[combat ? 3 : 4];
	}

	private static void UseSpacing(int delay, ref int __result)
	{
		if (OwnSpeed && delay < AiowMinMs) __result = Math.Max(delay, 0);
	}

	// The same rule as AIow's, for delays below its limit: the decision has to stand for that long.
	private static bool MayActSooner(object ___play, object decision, long now, int delay, bool proceed, ref bool __result)
	{
		if (!OwnSpeed || proceed || delay >= AiowMinMs) return true;
		if (!Equals(decision, dwellOn))
		{
			dwellOn = decision;
			dwellSince = now;
		}
		__result = (bool)___play.GetType().GetMethod("Ready", Any, new[] { typeof(long), typeof(int) })!.Invoke(___play, new object[] { now, delay })!
			&& now >= dwellSince + delay;
		return false;
	}

	// Short delays are of no use while AIow looks only every 50 ms. Its longer pause after an error is left alone.
	private static void LookSooner(object session)
	{
		if (!OwnSpeed || speeds[InFight ? 3 : 4] >= AiowMinMs) return;
		var next = session.GetType().GetField("nextPoll", Any)!;
		if ((long)next.GetValue(session)! - System.Environment.TickCount64 <= AiowMinMs) next.SetValue(session, 0L);
	}

	// Every step of the AI takes a few frames, and the game draws only 30 a second while its window is in the background.
	private static void FramesTick()
	{
		if (OwnSpeed)
		{
			if (!fastFrames)
			{
				fastFrames = true;
				vsyncBefore = DisplayServer.WindowGetVsyncMode();
				DisplayServer.WindowSetVsyncMode(DisplayServer.VSyncMode.Disabled);
			}
			if (Engine.MaxFps != FastFps) Engine.MaxFps = FastFps;
			return;
		}
		if (fastFrames)
		{
			fastFrames = false;
			DisplayServer.WindowSetVsyncMode(vsyncBefore);
		}
		// Also later: the game may have kept the value while its window was in the background.
		if (Engine.MaxFps == FastFps) Engine.MaxFps = SaveManager.Instance.SettingsSave.FpsLimit;
	}

	// The game has a mode without its own waits (cards moving, exhausting, monsters acting) that its settings do not
	// offer. It is only held in memory while the own speeds are on.
	private static void SkipTick()
	{
		if (!SaveManager.Instance.IsPrefsLoaded) return;
		PrefsSave prefs = SaveManager.Instance.PrefsSave;
		if (OwnSpeed && speeds[Skip] > 0f)
		{
			if (prefs.FastMode == FastModeType.Instant) return;
			fastModeBefore = prefs.FastMode;
			prefs.FastMode = FastModeType.Instant;
		}
		else if (fastModeBefore is { } before)
		{
			if (prefs.FastMode == FastModeType.Instant) prefs.FastMode = before;
			fastModeBefore = null;
		}
	}

	// The settings file always gets the player's own mode.
	private static void SaveOwnMode(PrefsSaveManager __instance, ref bool __state)
	{
		if (fastModeBefore is not { } before || __instance.Prefs is not { FastMode: FastModeType.Instant } prefs) return;
		prefs.FastMode = before;
		__state = true;
	}

	private static void SavedOwnMode(PrefsSaveManager __instance, bool __state)
	{
		if (__state) __instance.Prefs.FastMode = FastModeType.Instant;
	}

	private static void ToggleSpeed()
	{
		speedOn = !speedOn;
		Say(speedOn ? "속도 설정 켜짐: F8 창의 속도를 써요." : "속도 설정 꺼짐: AIow와 SpeedX의 원래 속도로 돌아가요.", 5);
	}

	private static float[] Choices(int which) => which == 0 ? GameSpeeds : which < 3 ? WaitSpeeds : which == Skip ? OffOn : Delays;
	private static void LoadSpeeds()
	{
		if (!File.Exists(SpeedPath)) return;
		string[] parts = File.ReadAllText(SpeedPath).Trim().Split((char)9);
		// Files from before the skip have one value less.
		if (parts.Length < Skip) return;
		for (int i = 0; i < Math.Min(parts.Length, speeds.Length); i++)
			if (float.TryParse(parts[i], NumberStyles.Float, CultureInfo.InvariantCulture, out float value) && Choices(i).Contains(value)) speeds[i] = value;
	}

	private static bool CanChange(int which, int way)
	{
		int at = Array.IndexOf(Choices(which), speeds[which]) + way;
		return at >= 0 && at < Choices(which).Length;
	}

	private static void ChangeSpeed(int which, int way)
	{
		if (!CanChange(which, way)) return;
		speeds[which] = Choices(which)[Array.IndexOf(Choices(which), speeds[which]) + way];
		Directory.CreateDirectory(OutDir);
		File.WriteAllText(SpeedPath, string.Join("\t", speeds.Select(s => s.ToString(CultureInfo.InvariantCulture))));
	}
}