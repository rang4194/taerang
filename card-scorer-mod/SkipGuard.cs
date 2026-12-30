using System.Threading.Tasks;
using Godot;
using HarmonyLib;
using MegaCrit.Sts2.Core.Multiplayer.Game;
using MegaCrit.Sts2.Core.Nodes.Rooms;
using MegaCrit.Sts2.Core.Nodes.Screens.Map;
using MegaCrit.Sts2.Core.Rooms;
using MegaCrit.Sts2.Core.Runs;

namespace CardScorer;

// SpeedX proceeds from a rest site or an event once more while the run is already travelling to the next room. That opens the map
// on top of the next room, and AIow's AI travels on without visiting it: shops, rests and events are skipped, and a chest stays closed.
// The game then still waits for that chest's relic, and the next treasure room fails to load, which stops the run.
public static partial class Entry
{
	private static Task? travel;

	private static void GuardRooms(Harmony harmony, System.Func<string, HarmonyMethod> mine)
	{
		harmony.Patch(typeof(NMapScreen).GetMethod("TravelToMapCoord", Any)!, postfix: mine(nameof(AfterTravelStarts)));
		harmony.Patch(typeof(NRestSiteRoom).GetMethod("OnProceedButtonReleased", Any)!, prefix: mine(nameof(NotWhileTravelling)));
		harmony.Patch(typeof(NEventRoom).GetMethod("Proceed", Any)!, prefix: mine(nameof(NoEventProceedWhileTravelling)));
		harmony.Patch(AiowType("Sts2AiMod.LiveEncoderBridge").GetMethod("Read", Any)!, postfix: mine(nameof(BackToChest)));
		harmony.Patch(typeof(TreasureRoomRelicSynchronizer).GetMethod("BeginRelicPicking", Any)!, prefix: mine(nameof(EndOldPicking)));
	}

	private static void AfterTravelStarts(Task __result)
	{
		travel = __result;
		refused.Clear();
	}

	private static bool NotWhileTravelling()
	{
		if (off || travel is not { IsCompleted: false }) return true;
		GD.Print("CardScorer: ignored a late proceed click");
		return false;
	}

	private static bool NoEventProceedWhileTravelling(ref Task __result)
	{
		if (off || travel is not { IsCompleted: false }) return true;
		GD.Print("CardScorer: ignored a late event proceed");
		__result = Task.CompletedTask;
		return false;
	}

	// Should the map still end up over an unopened chest, the AI closes it. No screen means "look again later" to AIow.
	private static void BackToChest(ref object? __result)
	{
		if (off || __result == null) return;
		object screen = __result;
		bool closed = false;
		Safely(() =>
		{
			if (Get(Get(screen, "Context")!, "Screen")!.ToString() != "Map" || !AiWanted || seenRun?.CurrentRoom is not TreasureRoom) return;
			if (RunManager.Instance?.TreasureRoomRelicSynchronizer?.CurrentRelics is not { Count: > 0 } || travel is { IsCompleted: false }) return;
			if (NMapScreen.Instance is not { IsOpen: true } map) return;
			map.Close(false);
			closed = true;
			GD.Print("CardScorer: closed the map over an unopened chest");
		});
		if (closed) __result = null;
	}

	// Without this the game throws here. Only for a single player: in multiplayer the picking belongs to everyone.
	private static void EndOldPicking(TreasureRoomRelicSynchronizer __instance, IRunState ____runState) => Safely(() =>
	{
		if (off || __instance.CurrentRelics == null || ____runState.Players.Count != 1) return;
		typeof(TreasureRoomRelicSynchronizer).GetMethod("EndRelicVoting", Any)!.Invoke(__instance, null);
		GD.Print("CardScorer: closed the relic picking left over from the last treasure room");
	});
}
