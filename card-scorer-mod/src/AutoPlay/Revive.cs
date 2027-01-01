using System;
using Godot;
using HarmonyLib;

namespace CardScorer;

// AIow switches its AI play off after three failed clicks in a row, which would end an unattended session. That only happens inside
// AiPlayController.Execute, so an AI switched off there is switched on again; one the user switched off (F5) stays off.
public static partial class Entry
{
	private const ulong FirstReviveMs = 2000;
	private const ulong LastReviveMs = 60_000;

	private static ulong reviveAt, revivedAt;
	private static ulong reviveDelay = FirstReviveMs;

	private static void GuardAiPlay(Harmony harmony, Func<string, HarmonyMethod> mine) =>
		harmony.Patch(AiowType("Sts2AiMod.AiPlayController").GetMethod("Execute", Any)!, prefix: mine(nameof(BeforeAiPlay)), finalizer: mine(nameof(AfterAiPlay)));

	// Auto combat (F7, once or always) runs through the same code, but it is not the AI play.
	private static void BeforeAiPlay(object __instance, out bool __state)
	{
		bool playing = false;
		Safely(() => playing = !off && (bool)Get(__instance, "Active")! && AiWanted && Get(liveSession!, "auto") is { } auto && !(bool)Get(auto, "On")! && !(bool)Get(auto, "Always")!);
		__state = playing;
	}

	private static void AfterAiPlay(object __instance, bool __state)
	{
		if (!__state) return;
		Safely(() =>
		{
			if ((bool)Get(__instance, "Active")!) return;
			ulong now = Time.GetTicksMsec();
			// It failed again soon after the last time: wait longer before each new try.
			reviveDelay = revivedAt != 0 && now - revivedAt < 60_000 ? Math.Min(reviveDelay * 2, LastReviveMs) : FirstReviveMs;
			reviveAt = now + reviveDelay;
			GD.Print($"CardScorer: AI play switched itself off, trying again in {reviveDelay / 1000} s");
		});
	}

	private static void ReviveTick(ulong time)
	{
		if (reviveAt == 0) return;
		if (AiWanted) { reviveAt = 0; return; }
		// Auto run still counts this run as the AI's.
		aiOnAt = time;
		if (time < reviveAt || !SwitchAiOn()) return;
		reviveAt = 0;
		revivedAt = time;
		GD.Print("CardScorer: AI play switched on again");
		Say("AI가 스스로 꺼져서 다시 켰어요. (끄기: F8 창의 AI 플레이)", 6);
	}

	private static object? CallSession(string method) => liveSession!.GetType().GetMethod(method, Any, Type.EmptyTypes)!.Invoke(liveSession, null);

	private static bool RunReady => liveSession != null && !(bool)Get(liveSession, "disposed")! && Get(liveSession, "loaded") != null && (bool)CallSession("SingleplayerRunReady")!;

	// As the F5 key would. Switched off by hand, so nothing may switch it on again.
	private static void ToggleAiPlay()
	{
		if (!AiWanted) { SwitchAiOn(); return; }
		reviveAt = 0;
		wakeAi = false;
		CallSession("ToggleAiPlay");
	}

	// As the F5 key would, once the run is ready for it.
	private static bool SwitchAiOn()
	{
		if (!RunReady) return false;
		CallSession("ToggleAiPlay");
		return true;
	}
}
