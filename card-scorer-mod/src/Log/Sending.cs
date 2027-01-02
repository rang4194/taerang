using System;
using System.Globalization;
using System.IO;
using System.Linq;
using System.Text;
using System.Threading.Tasks;

namespace CardScorer;

// Sending: posts log files to the user's own sheet (sheet-link.txt) or, without that file, to the author's.
public static partial class Entry
{
	private static bool quiet;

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

	// Without a sheet-link.txt the log goes to the author's sheet. That sheet takes choice logs only, so no key is needed.
	private const string SharedUrl = "https://script.google.com/macros/s/AKfycbxkWzri9j_6LCg7VkFjznLwOwPxCLHIuMw7n97zDyxqRr8FP5YtosxxlHYor7BobNGd/exec";
	private static bool toldShared;

	private static bool Shared => !File.Exists(Path.Combine(OutDir, "sheet-link.txt"));

	// Line 3 of sheet-link.txt replaces the PC name. The shared sheet never gets the PC name, only the made-up one in 이름.txt.
	private static string SenderName()
	{
		if (Shared)
		{
			string file = Path.Combine(OutDir, "이름.txt");
			string? guest = File.Exists(file) ? File.ReadAllLines(file).Select(l => l.Trim()).FirstOrDefault(l => l.Length > 0) : null;
			if (guest != null) return Clean(guest);
			guest = "손님-" + Random.Shared.Next(100000, 1000000).ToString(CultureInfo.InvariantCulture);
			Directory.CreateDirectory(OutDir);
			File.WriteAllText(file, guest, new UTF8Encoding(true));
			return guest;
		}
		string path = Path.Combine(OutDir, "sheet-link.txt");
		string? own = File.Exists(path) ? File.ReadAllLines(path).Select(l => l.Trim()).Where(l => l.Length > 0).ElementAtOrDefault(2) : null;
		return Clean(own ?? System.Environment.MachineName);
	}

	private static void SendLog(bool silent = false, string? over = null)
	{
		string? seed = over ?? unsentSeed ?? seenRun?.Rng.StringSeed;
		if (unsentSeed == seed) unsentSeed = null;
		if (seed == null || !File.Exists(LogPath(seed))) { Say("아직 기록된 선택이 없어요.", 6); return; }
		(string Url, string Key)? own = Link();
		if (own == null && !Shared) { Say("선택 기록을 저장했어요. sheet-link.txt의 주소와 열쇠를 확인해 주세요.", 8); return; }
		if (!silent) Say("선택 기록을 시트로 보내는 중...", 0);
		Send(own, File.ReadAllText(LogPath(seed)).Trim(), silent);
	}

	private static void Send((string Url, string Key)? own, string log, bool silent)
	{
		string url = own?.Url ?? SharedUrl;
		string text = (own is { } link ? $"LOG\t{link.Key}\n" : "SHARE\n") + log;
		quiet = silent;
		sending = Task.Run(async () =>
		{
			try { return "선택 기록: " + await Post(url, text).ConfigureAwait(false); }
			catch (InvalidOperationException e) when (e.Message.Contains("열쇠")) { throw new InvalidOperationException("앱스크립트를 새 코드로 다시 배포해 주세요. 기록은 PC에 남아 있어요."); }
		});
	}
}
