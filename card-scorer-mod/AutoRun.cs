using System;
using System.Linq;
using System.Reflection;
using Godot;
using MegaCrit.Sts2.Core.Nodes;
using MegaCrit.Sts2.Core.Nodes.GodotExtensions;
using MegaCrit.Sts2.Core.Nodes.Screens.CharacterSelect;
using MegaCrit.Sts2.Core.Nodes.Screens.GameOverScreen;
using MegaCrit.Sts2.Core.Nodes.Screens.MainMenu;
using MegaCrit.Sts2.Core.Runs;

namespace CardScorer;

// Auto run (Ctrl+Shift+F9, off at start): when a run that AIow's AI was playing ends, the result screen is clicked through,
// a new standard run with the same character and ascension is started, and the AI play is switched on again.
// It presses the game's own buttons, one a second. A run the user was playing, or an AI switched off by hand, is left alone.
public static partial class Entry
{
	private const ulong StepMs = 1000;
	private const ulong GiveUpMs = 120_000;

	private static bool autoRun;
	private static object? liveSession;
	private static NGameOverScreen? gameOver;
	private static bool aiWasOn;
	private static bool restarting;
	private static bool wakeAi;
	private static int wakeTries;
	private static string lastCharacter = "";
	private static int lastAscension;
	private static ulong nextStep, restartSince, aiOnAt;

	private static void BeforeSessionTick(object __instance) => liveSession = __instance;

	private static void AfterGameOver(NGameOverScreen __instance) => gameOver = __instance;

	private static void ToggleAutoRun()
	{
		autoRun = !autoRun;
		restarting = wakeAi = false;
		Say(autoRun ? "자동 다음 판 켜짐: AI가 하던 판이 끝나면 새 판을 시작해요." : "자동 다음 판 꺼짐 (Ctrl+Shift+F9: 켜기)", 6);
	}

	private static bool AiWanted => liveSession != null && !(bool)Get(liveSession, "disposed")! && (bool)Get(Get(liveSession, "auto")!, "AiWanted")!;

	private static void AutoRunTick(ulong time)
	{
		if (!autoRun || time < nextStep) return;
		nextStep = time + StepMs;
		bool playing = RunManager.Instance is { IsInProgress: true, HasRunEnded: false, IsAbandoned: false };
		if (playing)
		{
			if (restarting)
			{
				restarting = false;
				wakeAi = true;
				wakeTries = 0;
				restartSince = time;
			}
			if (wakeAi) WakeAi(time);
			else
			{
				// AIow may let go a moment before the run counts as ended.
				if (AiWanted) aiOnAt = time;
				aiWasOn = aiOnAt != 0 && time - aiOnAt < 5000;
			}
			if (seenRun is { } run && MegaCrit.Sts2.Core.Context.LocalContext.GetMe(run) is { } me)
			{
				lastCharacter = me.Character.Id.Entry;
				lastAscension = run.AscensionLevel;
			}
			return;
		}
		if (!restarting)
		{
			if (!aiWasOn || lastCharacter == "" || !Open(gameOver)) return;
			aiWasOn = false;
			restarting = true;
			restartSince = time;
		}
		if (time - restartSince > GiveUpMs)
		{
			restarting = false;
			GD.PushWarning("CardScorer: auto run gave up");
			Say("다음 판을 시작하지 못했어요. 직접 시작해 주세요.", 30);
			return;
		}
		StepToNextRun();
	}

	private static bool Open(Control? node) => node != null && GodotObject.IsInstanceValid(node) && node.IsInsideTree() && node.IsVisibleInTree();

	private static bool Press(object owner, string button)
	{
		if (Get(owner, button) is not NClickableControl control || !Open(control) || !control.IsEnabled) return false;
		control.ForceClick();
		return true;
	}

	private static void StepToNextRun()
	{
		if (Open(gameOver))
		{
			if (!Press(gameOver!, "_mainMenuButton")) Press(gameOver!, "_continueButton");
			return;
		}
		if (NGame.Instance?.MainMenu is not { } menu || !Open(menu)) return;
		switch (menu.SubmenuStack.Peek())
		{
			case null:
				Press(menu, "_singleplayerButton");
				break;
			case NSingleplayerSubmenu modes:
				Press(modes, "_standardButton");
				break;
			case NCharacterSelectScreen select:
				var button = ((Node)Get(select, "_charButtonContainer")!).GetChildren().OfType<NCharacterSelectButton>()
					.FirstOrDefault(b => !b.IsRandom && !b.IsLocked && b.Character.Id.Entry == lastCharacter);
				if (button == null) return;
				if (!ReferenceEquals(Get(select, "_selectedButton"), button)) { button.Select(); return; }
				if (select.Lobby.Ascension != lastAscension)
				{
					var panel = (NAscensionPanel)Get(select, "_ascensionPanel")!;
					typeof(NAscensionPanel).GetMethod("SetAscensionLevel", Any)!.Invoke(panel, new object[] { lastAscension });
					return;
				}
				Press(select, "_embarkButton");
				break;
		}
	}

	// The new run has a new AIow session with its AI play off. It is switched on once, as the F5 key would.
	private static void WakeAi(ulong time)
	{
		if (AiWanted)
		{
			// Still on a moment later: AIow accepted it.
			if (wakeTries++ > 0) wakeAi = false;
			return;
		}
		wakeTries = 0;
		if (time - restartSince > GiveUpMs)
		{
			wakeAi = false;
			Say("새 판에서 AI를 켜지 못했어요. F5를 눌러 주세요.", 30);
			return;
		}
		if (liveSession == null || (bool)Get(liveSession, "disposed")! || Get(liveSession, "loaded") == null) return;
		object session = liveSession;
		MethodInfo Method(string name) => session.GetType().GetMethod(name, Any, Type.EmptyTypes)!;
		if ((bool)Method("SingleplayerRunReady").Invoke(session, null)!) Method("ToggleAiPlay").Invoke(session, null);
	}
}
