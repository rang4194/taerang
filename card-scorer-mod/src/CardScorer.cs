using System;
using System.IO;
using System.Linq;
using System.Reflection;
using System.Text.RegularExpressions;
using System.Threading.Tasks;
using Godot;
using MegaCrit.Sts2.Core.Helpers;
using MegaCrit.Sts2.Core.Modding;

namespace CardScorer;

// Writes down the win rate AIow computed for every choice of a run and sends it to a Google Sheet (ChoiceLog.cs).
// A run is sent by itself after each floor and when it ends, the AI's runs every three minutes (AiLog.cs).
// F8: opens a panel with a button for each of the switches below (ControlPanel.cs).
// Ctrl+Shift+F3: starts the next run by itself when a run played by the AI ends, off or on (AutoRun.cs).
// Ctrl+Alt+F3: hides what moves in combat, or shows it again (LessMotion.cs).
// Ctrl+Alt+F8: turns the whole mod off or on again. It starts on every time the game starts.
// It only reads AIow's values. It never clicks a choice; only the auto run presses menu buttons, between runs.
[ModInitializer("Initialize")]
public static partial class Entry
{
	private const BindingFlags Any = BindingFlags.Instance | BindingFlags.Static | BindingFlags.Public | BindingFlags.NonPublic;

	private static readonly string OutDir = FindOutDir();

	private static Assembly? aiow;
	private static ulong hideAt;
	private static bool keyWasDown, autoKeyWasDown;
	private static bool off;
	private static Task<string>? sending;
	private static CanvasLayer? layer;
	private static Label? label;

	public static void Initialize()
	{
		if (Engine.GetMainLoop() is SceneTree tree)
		{
			tree.ProcessFrame += Tick;
			GD.Print("CardScorer ready");
		}
		else
		{
			GD.PushWarning("CardScorer: no scene tree");
		}
	}

	private static void Tick()
	{
		try
		{
			LogTick();
			Safely(() => MotionTick(Time.GetTicksMsec()));
			Safely(FramesTick);
			Safely(SkipTick);
			bool down = Input.IsKeyPressed(Key.F8);
			bool pressed = down && !keyWasDown;
			keyWasDown = down;
			bool ctrl = Input.IsKeyPressed(Key.Ctrl), alt = Input.IsKeyPressed(Key.Alt);
			if (pressed && ctrl && alt) Toggle();
			Safely(() => PanelTick(Time.GetTicksMsec(), pressed && !ctrl && !alt && !Input.IsKeyPressed(Key.Shift)));
			bool autoDown = Input.IsKeyPressed(Key.F3) && Input.IsKeyPressed(Key.Ctrl) && Input.IsKeyPressed(Key.Shift);
			if (autoDown && !autoKeyWasDown && !off) ToggleAutoRun();
			autoKeyWasDown = autoDown;
			if (sending is { IsCompleted: true } done)
			{
				sending = null;
				BatchAnswered(done.IsCompletedSuccessfully);
				lastSent = DateTime.Now.ToString("HH:mm") + (done.IsCompletedSuccessfully ? " 성공" : " 실패 (나중에 다시 보내요)");
				if (!done.IsCompletedSuccessfully) Say("시트 전송 실패: " + done.Exception!.GetBaseException().Message, 15);
				else if (!quiet) Say(done.Result, 15);
				quiet = false;
			}
			if (hideAt != 0 && Time.GetTicksMsec() > hideAt)
			{
				hideAt = 0;
				if (layer != null) layer.Visible = false;
			}
		}
		catch (Exception e)
		{
			GD.PushWarning("CardScorer: " + e);
			Say("오류: " + (e.InnerException ?? e).Message, 8);
		}
	}

	private static void Toggle()
	{
		off = !off;
		if (off)
		{
			seenScreen = null;
			picking = null;
			picked.Clear();
		}
		Say(off ? "보조 모드 꺼짐 (Ctrl+Alt+F8: 켜기)" : "보조 모드 켜짐", 5);
	}

	// Documents\CardScorer, unless a link file already sits in the folder the first version used.
	private static string FindOutDir()
	{
		string first = Path.Combine(System.Environment.GetFolderPath(System.Environment.SpecialFolder.DesktopDirectory), "IF");
		return File.Exists(Path.Combine(first, "sheet-link.txt")) ? first : Path.Combine(System.Environment.GetFolderPath(System.Environment.SpecialFolder.MyDocuments), "CardScorer");
	}

	private static Type AiowType(string name) => aiow!.GetType(name, throwOnError: true)!;

	private static object? Get(object target, string name)
	{
		Type type = target.GetType();
		PropertyInfo? property = type.GetProperty(name, Any);
		if (property != null) return property.GetValue(target);
		FieldInfo field = type.GetField(name, Any) ?? throw new MissingMemberException(type.Name, name);
		return field.GetValue(target);
	}

	private static string Clean(string text) => Regex.Replace(Regex.Replace(text, @"\[img[^\]]*\].*?\[/img\]", "◆").StripBbCode(), @"\s+", " ").Trim();

	private static string CharacterName(string id) => id switch
	{
		"SILENT" => "사일런트",
		"NECROBINDER" => "네크로바인더",
		"IRONCLAD" => "아이언클래드",
		"DEFECT" => "디펙트",
		"REGENT" => "리젠트",
		_ => id
	};

	private static void Say(string text, int seconds)
	{
		if (layer == null || !GodotObject.IsInstanceValid(layer))
		{
			layer = new CanvasLayer { Layer = 120 };
			label = new Label { Position = new Vector2(40f, 150f), MouseFilter = Control.MouseFilterEnum.Ignore };
			label.AddThemeFontSizeOverride("font_size", 26);
			label.AddThemeColorOverride("font_outline_color", Colors.Black);
			label.AddThemeConstantOverride("outline_size", 8);
			layer.AddChild(label);
			((SceneTree)Engine.GetMainLoop()).Root.AddChild(layer);
		}
		label!.Text = text;
		layer.Visible = true;
		hideAt = seconds > 0 ? Time.GetTicksMsec() + (ulong)seconds * 1000 : 0;
	}
}
