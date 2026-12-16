# 第三方音效素材

MetPoker 选用了 Kenney Vleugels（Kenney.nl）的 Casino Audio 1.1 音效。发布页与 ZIP 内 `License.txt` 都标明 Creative Commons Zero 1.0（CC0）。仓库只保留以下六个原版 OGG 文件，共 43,255 字节。[OpenGameArt 发布页](https://opengameart.org/content/54-casino-sound-effects-cards-dice-chips) · [作者项目页](https://kenney.nl/assets/casino-audio) · [CC0 1.0](https://creativecommons.org/publicdomain/zero/1.0/)

| 用途 | 原始文件 | `frontend/src/assets/audio/` |
|---|---|---|
| 开手发牌 | `Audio/card-slide-4.ogg` | `deal.ogg` |
| 翻出公共牌 | `Audio/card-place-2.ogg` | `board.ogg` |
| 过牌 | `Audio/chip-lay-1.ogg` | `check.ogg` |
| 弃牌 | `Audio/card-shove-3.ogg` | `fold.ogg` |
| 跟注 | `Audio/chips-stack-2.ogg` | `call.ogg` |
| 下注、加注与全押 | `Audio/chips-collide-2.ogg` | `chips.ogg` |

审阅的 `kenney_casino-audio.zip` SHA-256 为 `f36250766ac5bc378c13708ddf12a23a8e54a3251f8d482c7536e51b5dbafa18`。[原始 ZIP](https://opengameart.org/sites/default/files/kenney_casino-audio.zip)

轮到自己及结算提示由原生 Web Audio 合成短音。素材采用相应的 CC0 授权，MetPoker 仓库授权遵循[决策 Q-006](DECISIONS.md)。
