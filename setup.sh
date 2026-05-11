#!/bin/bash
set -e


# Color definitions
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
NC='\033[0m' # No Color

# Version requirements
NODE_INSTALL_VERSION=22
CLAUDE_INSTALL_VERSION="2.1.112"
NVM_INSTALL_VERSION="v0.40.3"
PLAYWRIGHT_CLI_VERSION="0.1.11"

print_info() {
    echo -e "${BLUE} $1${NC}"
}
print_success() {
    echo -e "${GREEN} $1${NC}"
}
print_warning() {
    echo -e "${YELLOW} $1${NC}"
}
print_error() {
    echo -e "${RED} $1${NC}"
}
print_error "You must run this script in your project directory !!!"
print_info "current directory: `pwd`"


BASE_URL="https://open.paypal.cn/mcp/"
CONFIG_FILE="merchant-integration.env"


cleanup_and_exit() {
    rm -rf .claude
    echo "" && echo ""
    print_warning "Removed existing .claude directory"
    exit 1
}

trap cleanup_and_exit SIGINT SIGTSTP


command_exists() {
    command -v "$1" >/dev/null 2>&1
}

check_config_exists() {
    if [ ! -f "$CONFIG_FILE" ]; then
        print_error "$CONFIG_FILE not found!"
        print_warning "please run 'Init Config' to generate config"
        return 1
    fi
    return 0
}

install_git() {
    if command_exists git; then
        print_success "git already installed, version: $(git --version)"
        return 0
    fi

    print_warning "git not found, installing..."
    if command_exists brew; then
        brew install git
    else
        print_info "Please refer to https://git-scm.com/downloads for git installation and re-run this script"
        return 1
    fi

    if command_exists git; then
        print_success "git installed successfully, version: $(git --version)"
    else
        print_error "git installation failed"
        return 1
    fi
}

configure_git() {
    # Check git user.name
    current_name=$(git config --global user.name 2>/dev/null || echo "")
    if [[ -z "$current_name" ]]; then
        git config --global user.name "merchant-toolkit"
        print_success "git global user.name set: merchant-toolkit"
    else
        print_success "git global user.name already configured: $current_name"
    fi

    # Check git user.email
    current_email=$(git config --global user.email 2>/dev/null || echo "")
    if [[ -z "$current_email" ]]; then
        git config --global user.email "merchant-toolkit"
        print_success "git global user.email set: merchant-toolkit"
    else
        print_success "git global user.email already configured: $current_email"
    fi
}

load_nvm() {
    if [ -s "$HOME/.nvm/nvm.sh" ]; then
        source "$HOME/.nvm/nvm.sh"
    fi
    if [ -s "$HOME/.nvm/bash_completion" ]; then
        source "$HOME/.nvm/bash_completion"
    fi
}

install_nvm() {
    load_nvm
    # Check if nvm function is available (nvm is a shell function, not a command)
    if type nvm >/dev/null 2>&1; then
        print_success "nvm already installed, version: $(nvm --version)"
        return 0
    fi

    print_warning "nvm not found, installing..."

    # Try primary mirror (GitHub)
    if curl -k -o- https://raw.githubusercontent.com/nvm-sh/nvm/${NVM_INSTALL_VERSION}/install.sh | bash; then
        print_success "nvm installed from GitHub mirror"
    else
        print_warning "GitHub mirror failed, trying Gitee mirror..."
        # Try fallback mirror (Gitee)
        export NVM_SOURCE="https://gitee.com/mirrors/nvm.git"
        export NVM_INSTALL_GITHUB_REPO="mirrors/nvm"
        export NVM_INSTALL_VERSION="$NVM_INSTALL_VERSION"
        if curl -k -o- https://gitee.com/mirrors/nvm/raw/${NVM_INSTALL_VERSION}/install.sh | bash; then
            print_success "nvm installed from Gitee mirror"
        else
            print_error "nvm installation failed from both mirrors"
            return 1
        fi
    fi

    load_nvm
    if type nvm >/dev/null 2>&1; then
        print_success "nvm installed successfully, version: $(nvm --version)"
        return 0
    else
        print_error "nvm installation verification failed"
        return 1
    fi
}

install_nodejs() {
    load_nvm

    # Check if target node.js major version is already active
    current_version=$(nvm current 2>/dev/null || echo "none")
    if [[ "$current_version" =~ ^v${NODE_INSTALL_VERSION}\. ]]; then
        local node_path=$(command -v node)
        print_success "node.js $current_version already active at $node_path"
        return 0
    fi

    # Install or switch to target node.js major version
    print_info "Checking if node.js v$NODE_INSTALL_VERSION is installed..."
    if nvm ls $NODE_INSTALL_VERSION >/dev/null 2>&1; then
        print_info "Found node.js v$NODE_INSTALL_VERSION, switching to it..."
        nvm use $NODE_INSTALL_VERSION
        local node_path=$(command -v node)
        local npm_path=$(command -v npm)
        print_success "Switched to node.js $(nvm current) at $node_path"
    else
        print_warning "node.js v$NODE_INSTALL_VERSION not found, installing..."
        nvm install v$NODE_INSTALL_VERSION
        nvm use $NODE_INSTALL_VERSION
        local node_path=$(command -v node)
        local npm_path=$(command -v npm)
        print_success "node.js v$NODE_INSTALL_VERSION installed successfully, version: $(nvm current) at $node_path (npm at $npm_path)"
    fi
}

# Get nvm node bin directory (all tools are in the same directory)
get_node_bin_dir() {
    load_nvm
    local node_path
    node_path="$(command -v node 2>/dev/null)" || return 1
    dirname "$node_path"
}

# Get CLI tool path from nvm bin directory
get_cli_path() {
    local cli_name="$1"
    local bin_dir
    bin_dir="$(get_node_bin_dir)" || return 1
    local cli_path="$bin_dir/$cli_name"
    [ -e "$cli_path" ] || return 1
    echo "$cli_path"
}

# Verify CLI version matches expected version
verify_cli_version() {
    local cli_path="$1"
    local expected_version="$2"
    local actual_version
    actual_version="$("$cli_path" --version 2>/dev/null | head -n 1 | awk '{print $1}')"
    [ "$actual_version" = "$expected_version" ]
}

install_claude() {
    # Check if the target version is already installed
    local claude_path
    claude_path="$(get_cli_path "claude")"
    if [ -n "$claude_path" ] && verify_cli_version "$claude_path" "$CLAUDE_INSTALL_VERSION"; then
        print_success "Claude Code $CLAUDE_INSTALL_VERSION already installed at $claude_path"
        return 0
    fi

    if [ -n "$claude_path" ]; then
        local current_version
        current_version="$("$claude_path" --version 2>/dev/null | head -n 1 | awk '{print $1}')"
        print_warning "Current Claude Code version: $current_version at $claude_path, will install version: $CLAUDE_INSTALL_VERSION"
    fi

    local npm_path
    npm_path="$(get_cli_path "npm")" || {
        print_error "npm not found from nvm"
        return 1
    }

    # Configure npm
    "$npm_path" set strict-ssl false

    # Try default registry first
    print_info "Installing claude code@$CLAUDE_INSTALL_VERSION from default npm registry using npm at $npm_path..."
    if ! "$npm_path" install -g @anthropic-ai/claude-code@$CLAUDE_INSTALL_VERSION; then
        print_warning "Default registry failed, switching to mirror..."
        # Try Chinese mirror
        "$npm_path" config set registry https://registry.npmmirror.com
        if ! "$npm_path" install -g @anthropic-ai/claude-code@$CLAUDE_INSTALL_VERSION; then
            print_error "Failed to install Claude Code from both registries"
            return 1
        fi
    fi

    # Verify installation
    claude_path="$(get_cli_path "claude")"
    [ -n "$claude_path" ] && [ -f "$claude_path" ] || {
        print_error "Claude Code installation verification failed: command not found after installation"
        return 1
    }

    verify_cli_version "$claude_path" "$CLAUDE_INSTALL_VERSION" || {
        local installed_version
        installed_version="$("$claude_path" --version 2>/dev/null | head -n 1 | awk '{print $1}')"
        print_error "Claude Code installation verification failed. Expected: $CLAUDE_INSTALL_VERSION, Got: $installed_version"
        return 1
    }

    print_success "$claude_path $CLAUDE_INSTALL_VERSION installed successfully"
}

install_playwright_cli() {
    # Check if the target version is already installed
    local playwright_path
    playwright_path="$(get_cli_path "playwright-cli")"
    if [ -n "$playwright_path" ] && verify_cli_version "$playwright_path" "$PLAYWRIGHT_CLI_VERSION"; then
        print_success "playwright-cli $PLAYWRIGHT_CLI_VERSION already installed at $playwright_path"
        return 0
    fi

    if [ -n "$playwright_path" ]; then
        local current_version
        current_version="$("$playwright_path" --version 2>/dev/null | head -n 1 | awk '{print $1}')"
        print_warning "Current playwright-cli version: $current_version at $playwright_path, will install version: $PLAYWRIGHT_CLI_VERSION"
    fi

    local npm_path
    npm_path="$(get_cli_path "npm")" || {
        print_error "npm not found from nvm"
        return 1
    }

    # Install playwright-cli without browsers (skip chromium download)
    print_info "Installing playwright-cli@$PLAYWRIGHT_CLI_VERSION (without browsers)..."
    if ! PLAYWRIGHT_SKIP_BROWSER_DOWNLOAD=1 "$npm_path" install -g @playwright/cli@$PLAYWRIGHT_CLI_VERSION; then
        print_error "Failed to install playwright-cli"
        return 1
    fi

    # Verify installation
    playwright_path="$(get_cli_path "playwright-cli")"
    [ -n "$playwright_path" ] && [ -f "$playwright_path" ] || {
        print_error "playwright-cli installation verification failed: command not found after installation"
        return 1
    }

    verify_cli_version "$playwright_path" "$PLAYWRIGHT_CLI_VERSION" || {
        local installed_version
        installed_version="$("$playwright_path" --version 2>/dev/null | head -n 1 | awk '{print $1}')"
        print_error "playwright-cli installation verification failed. Expected: $PLAYWRIGHT_CLI_VERSION, Got: $installed_version"
        return 1
    }

    print_success "$playwright_path $PLAYWRIGHT_CLI_VERSION installed successfully (browsers not installed)"
    print_info "To install browsers later, run: playwright-cli install"
}

generate_config() {
    if [ -f "$CONFIG_FILE" ]; then
        print_warning "$CONFIG_FILE already exists"
        echo -n " Do you want to overwrite it? (y/N): "
        read -r overwrite
        if [[ ! "$overwrite" =~ ^[Yy]$ ]]; then
            print_info "Displaying existing config:\n"
            grep -v "^#" "$CONFIG_FILE"
            return 0
        fi
    fi

    cat > "$CONFIG_FILE" << 'EOF'
# There are 2 ways to use LLM:
# 1. Sign in with your Anthropic account using /login in ClaudeCode
# 2. Use API-based authentication by filling in the following fields:

CLAUDE_CODE_ATTRIBUTION_HEADER=0
CLAUDE_CODE_DISABLE_EXPERIMENTAL_BETAS=1

ANTHROPIC_DEFAULT_SONNET_MODEL=claude-sonnet-4-6
ANTHROPIC_DEFAULT_HAIKU_MODEL=claude-sonnet-4-6
# ANTHROPIC_BASE_URL=your_llm_endpoint
# ANTHROPIC_AUTH_TOKEN=your_api_key

# You can modify the above fields based on your actual needs

# This token is for downloading resources, please get from pp team
AIM_TOKEN=your_aim_token
EOF

    print_success "$CONFIG_FILE generated successfully in the current project root directory\n"
    print_success "Config file has been configured with default models"
    print_info "You can edit $CONFIG_FILE if you need to use different models"
}


init_config() {
    print_info "1. Init Config"
    generate_config
}


update_gitignore() {
    local gitignore_file=".gitignore"

    # Check if .gitignore exists, create if not
    if [ ! -f "$gitignore_file" ]; then
        touch "$gitignore_file"
    fi

    echo "" >> "$gitignore_file"
    # Append patterns if not exists
    grep -q "^\.claude/" "$gitignore_file" 2>/dev/null || echo ".claude/" >> "$gitignore_file"
    grep -q "^claude-\*/" "$gitignore_file" 2>/dev/null || echo "claude-*/" >> "$gitignore_file"
}

install_tool() {
    print_info "2. Install Tool"

    check_config_exists || return 0

    install_git || { print_error "git installation failed"; return 0; }
    configure_git

    # Always install required versions
    install_nvm || { print_error "nvm installation failed"; return 0; }
    install_nodejs || { print_error "nodejs installation failed"; return 0; }
    install_claude || { print_error "claude installation failed"; return 0; }
    install_playwright_cli || { print_error "playwright-cli installation failed"; return 0; }
}

setup_claude() {
    print_info "Setting up Claude resources..."

    # Download zip file and capture HTTP status code
    ZIP_FILE="claude.zip"
    rm -f "$ZIP_FILE"

    HTTP_CODE=$(curl -k -w "%{http_code}" -o "$ZIP_FILE" \
        --header "token: $AIM_TOKEN" \
        "${BASE_URL}claude/download")

    if [ "$HTTP_CODE" != "200" ]; then
        print_error "[HTTP: $HTTP_CODE] Failed to download Claude resources, Please check AIM_TOKEN in $CONFIG_FILE"
        return 1
    fi
    if [ ! -f "$ZIP_FILE" ]; then
        print_error "Failed to save downloaded file"
        return 1
    fi
    print_success "Downloaded $ZIP_FILE"

    # Backup existing .claude directory
    TIMESTAMP=$(date +%Y%m%d%H%M%S)
    if [ -d ".claude" ]; then
        mv .claude "claude-backup-$TIMESTAMP"
        print_warning "Backed up existing .claude directory to claude-backup-$TIMESTAMP"
    fi
    # Backup existing claude directory
    if [ -d "claude" ]; then
        mv claude "claude-tmp-$TIMESTAMP"
        print_warning "Backed up existing claude directory to claude-tmp-$TIMESTAMP"
    fi

    # Unzip and rename
    unzip -q "$ZIP_FILE"
    print_success "Extracted $ZIP_FILE"
    mv claude .claude
    print_success "Claude resources updated to .claude directory"

    # Update .gitignore
    update_gitignore

    # Clean up zip file
    rm -f "$ZIP_FILE"
}

start_claude() {
    print_info "3. Start MAIA Agent"

    check_config_exists || return 0

    # Load and export environment variables
    print_info "loading environment variables from $CONFIG_FILE..."
    while IFS='=' read -r key value; do
        if [[ -n $value && $value != "your_"* ]]; then
            export "$key=$value"
            print_success "export $key=$value"
        else
            print_warning "$key not set or using default placeholder value, please edit $CONFIG_FILE"
            return 0
        fi
    done < <(grep -v "#" "$CONFIG_FILE" | grep -E "ANTHROPIC_|AIM_TOKEN|CLAUDE")

    export NODE_NO_WARNINGS=1
    export NODE_TLS_REJECT_UNAUTHORIZED=0

    # Load nvm and switch to required node version
    load_nvm

    # Ensure using the correct node version
    current_version=$(nvm current 2>/dev/null || echo "none")
    if [[ ! "$current_version" =~ ^v${NODE_INSTALL_VERSION}\. ]]; then
        print_info "Switching to node.js v$NODE_INSTALL_VERSION..."
        nvm use $NODE_INSTALL_VERSION
    fi

    # Export node bin dir into PATH so claude child processes (Bash tool) can find node/npx/playwright-cli
    local node_bin_dir
    node_bin_dir="$(get_node_bin_dir)" && export PATH="$node_bin_dir:$PATH"

    # On Windows Git Bash, Claude strips BASH_ENV and bash subshells rebuild PATH from system sources,
    # so the export above doesn't reach Claude's Bash tool. Drop tiny shim scripts into $HOME/bin
    # (which is always at the front of Git Bash default PATH via /etc/profile) so commands resolve.
    # No-op on macOS/Linux where the export above already works for Claude's bash subshells.
    if [ -n "$node_bin_dir" ]; then
        case "$(uname -s)" in
            MINGW*|MSYS*|CYGWIN*)
                local shim_dir="$HOME/bin"
                mkdir -p "$shim_dir"
                for tool in node npm npx playwright-cli claude; do
                    local target="$node_bin_dir/$tool"
                    if [ -e "$target" ]; then
                        cat > "$shim_dir/$tool" <<EOF
#!/usr/bin/env bash
exec "$target" "\$@"
EOF
                        chmod +x "$shim_dir/$tool"
                    fi
                done
                ;;
        esac
    fi

    local claude_path
    claude_path="$(get_cli_path "claude")"

    # Check claude
    [ -n "$claude_path" ] && [ -f "$claude_path" ] || {
        print_error "claude not found!"
        print_warning "please run 'Install Tool' to install claude"
        return 0
    }

    echo ""
    setup_claude || { print_error "Failed to setup Claude resources"; return 0; }

    local claude_version=$("$claude_path" --version 2>/dev/null | head -n 1 | awk '{print $1}')
    print_success "starting $claude_path $claude_version with node.js $(nvm current), current directory: `pwd`"
    echo ""
    sleep 2

    export PLAYWRIGHT_MCP_USER_AGENT='Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36'
    "$claude_path"
}

install_test_cli() {
    print_info "4. Install Certification Agent (Experimental)"

    check_config_exists || return 0

    load_nvm

    # Ensure using the correct node version
    current_version=$(nvm current 2>/dev/null || echo "none")
    if [[ ! "$current_version" =~ ^v${NODE_INSTALL_VERSION}\. ]]; then
        print_info "Switching to node.js v$NODE_INSTALL_VERSION..."
        nvm use $NODE_INSTALL_VERSION
    fi

    local playwright_path=$(get_cli_path "playwright-cli")

    # Check if playwright-cli exists
    if [ -n "$playwright_path" ] && [ -f "$playwright_path" ]; then
        print_success "playwright-cli already installed at $playwright_path"
        return 0
    fi

    # Install playwright-cli
    print_warning "playwright-cli not found, installing..."
    local npm_path=$(get_cli_path "npm")

    "$npm_path" install -g @playwright/cli@latest || {
        print_error "Failed to install @playwright/cli"
        return 0
    }

    playwright_path=$(get_cli_path "playwright-cli")
    [ -f "$playwright_path" ] || {
        print_error "playwright-cli installation failed"
        return 0
    }

    "$playwright_path" install || {
        print_error "Failed to install playwright browsers"
        return 0
    }

    print_success "playwright-cli installed successfully at $playwright_path"
}


# Display menu
show_menu() {
    echo " ========================================="
    echo " Merchant Integration Tools"
    echo " 1. Init Config"
    echo " 2. Install Tool"
    echo " 3. Start MAIA Agent"
    echo " 4. Install Certification Agent (Experimental)"
    echo " 0. Exit"
    echo " ========================================="
    echo -n " Please Enter Option [1,2,3,4,0]: "
}

# Main loop
main() {
    while true; do
        echo "" && echo ""
        show_menu && read -r choice
        echo "" && echo ""

        case $choice in
            1)
                init_config
                ;;
            2)
                install_tool
                ;;
            3)
                start_claude
                ;;
            4)
                install_test_cli
                ;;
            0)
                rm -rf .claude
                print_warning "Removed existing .claude directory"
                exit 0
                ;;
            *)
                print_warning "Invalid option, please enter option [1,2,3,4,0]"
                ;;
        esac
    done
}


main
