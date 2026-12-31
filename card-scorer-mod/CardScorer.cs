using System;
using System.IO;
using System.Linq;
using System.Reflection;
using System.Text;
using System.Text.RegularExpressions;
using System.Threading.Tasks;
using Godot;
using MegaCrit.Sts2.Core.Helpers;
using MegaCrit.Sts2.Core.Modding;

namespace CardScorer;

// Writes down the win rate AIow computed for every choice of a run and sends it to a Google Sheet (ChoiceLog.cs).
// Shift+Alt+F8: sends the choice log of the current run now. It is also sent by itself after each floor and when the run ends.
// Ctrl+Shift+F8: turns the separate log of the AI's own choices off or on again (AiLog.cs).
// Ctrl+Shift+F3: starts the next run by itself when a run played by the AI ends, off or on (AutoRun.cs).
// Ctrl+Alt+F3: stops or restarts the movement of the monsters (StillMonsters.cs).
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
			Safely(() => CollectTick(Time.GetTicksMsec()));
			Safely(StillTick);
			bool down = Input.IsKeyPressed(Key.F8);
			bool pressed = down && !keyWasDown;
			keyWasDown = down;
			if (pressed && Input.IsKeyPressed(Key.Alt))
			{
				if (Input.IsKeyPressed(Key.Ctrl)) Toggle();
				else if (!off && sending == null && Input.IsKeyPressed(Key.Shift)) SendNow();
			}
			else if (pressed && !off && Input.IsKeyPressed(Key.Ctrl) && Input.IsKeyPressed(Key.Shift)) ToggleAiLog();
			bool autoDown = Input.IsKeyPressed(Key.F3) && Input.IsKeyPressed(Key.Ctrl) && Input.IsKeyPressed(Key.Shift);
			if (autoDown && !autoKeyWasDown && !off) ToggleAutoRun();
			autoKeyWasDown = autoDown;
			if (sending is { IsCompleted: true } done)
			{
				sending = null;
				BatchAnswered(done.IsCompletedSuccessfully);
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

	private static (string Url, string Key)? Link()
	{
		string path = Path.Combine(OutDir, "sheet-link.txt");
		string[] lines = File.Exists(path) ? File.ReadAllLines(path).Select(l => l.Trim()).Where(l => l.Length > 0).ToArray() : Array.Empty<string>();
		return lines.Length >= 2 && lines[0].StartsWith("https://script.google.com/macros/s/", StringComparison.Ordinal) && lines[0].EndsWith("/exec", StringComparison.Ordinal) ? (lines[0], lines[1]) : null;
	}

	private static async Task<string> Post(string url, string text)
	{
		using var client = new System.Net.Http.HttpClient { Timeout = TimeSpan.FromSeconds(90) };
		using var content = new System.Net.Http.StringContent(text, Encoding.UTF8, "text/plain");
		using var response = await client.PostAsync(url, content).ConfigureAwait(false);
		string reply = (await response.Content.ReadAsStringAsync().ConfigureAwait(false)).Trim();
		if (reply.StartsWith("OK ", StringComparison.Ordinal)) return $"시트에 {reply[3..]}개 기입 완료.";
		if (reply.StartsWith("ERR ", StringComparison.Ordinal)) throw new InvalidOperationException(reply[4..]);
		throw new InvalidOperationException($"웹앱 응답이 이상해요 (HTTP {(int)response.StatusCode}). 배포 설정을 확인해 주세요.");
	}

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
